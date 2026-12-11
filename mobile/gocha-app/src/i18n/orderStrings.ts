/**
 * Words for the order screens (3-12): the business's Orders screen, the
 * customer's Order history and the order / reservation detail. Kept apart
 * from strings.ts so parallel Phase 3 work does not edit the same
 * dictionaries; `translate()` reads it after photoStrings.ts. One entry per
 * key with every language side by side; a missing language falls back to
 * English. `{count}`-style placeholders are filled by the caller with `.replace`.
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  // Entry points and lists
  "orders.title": { en: "Orders", he: "הזמנות", es: "Pedidos", fr: "Commandes", ar: "الطلبات", ru: "Заказы", de: "Bestellungen", pt: "Pedidos" },
  "orders.settingsRowHint": { en: "Orders and reservations for {name}", he: "הזמנות ושריונים עבור {name}", es: "Pedidos y reservas de {name}", fr: "Commandes et réservations de {name}", ar: "طلبات وحجوزات {name}", ru: "Заказы и брони: {name}", de: "Bestellungen und Reservierungen für {name}", pt: "Pedidos e reservas de {name}" },
  "orders.historyTitle": { en: "Order history", he: "היסטוריית הזמנות", es: "Historial de pedidos", fr: "Historique des commandes", ar: "سجل الطلبات", ru: "История заказов", de: "Bestellverlauf", pt: "Histórico de pedidos" },
  "orders.tab.orders": { en: "Orders", he: "הזמנות", es: "Pedidos", fr: "Commandes", ar: "الطلبات", ru: "Заказы", de: "Bestellungen", pt: "Pedidos" },
  "orders.tab.reservations": { en: "Reservations", he: "שריונים", es: "Reservas", fr: "Réservations", ar: "الحجوزات", ru: "Брони", de: "Reservierungen", pt: "Reservas" },
  "orders.tabsLabel": { en: "Show orders or reservations", he: "הצגת הזמנות או שריונים", es: "Ver pedidos o reservas", fr: "Afficher les commandes ou les réservations", ar: "عرض الطلبات أو الحجوزات", ru: "Показать заказы или брони", de: "Bestellungen oder Reservierungen anzeigen", pt: "Ver pedidos ou reservas" },
  "orders.filter.active": { en: "Active", he: "פעילות", es: "Activos", fr: "En cours", ar: "نشطة", ru: "Активные", de: "Aktiv", pt: "Ativos" },
  "orders.filter.awaiting_payment": { en: "Awaiting payment", he: "ממתינות לתשלום", es: "Pendientes de pago", fr: "En attente de paiement", ar: "بانتظار الدفع", ru: "Ждут оплаты", de: "Zahlung ausstehend", pt: "Aguardando pagamento" },
  "orders.filter.done": { en: "Done", he: "הושלמו", es: "Terminados", fr: "Terminées", ar: "مكتملة", ru: "Выполнены", de: "Erledigt", pt: "Concluídos" },
  "orders.filter.cancelled": { en: "Cancelled", he: "בוטלו", es: "Cancelados", fr: "Annulées", ar: "ملغاة", ru: "Отменены", de: "Storniert", pt: "Cancelados" },
  "orders.filter.all": { en: "All", he: "הכול", es: "Todos", fr: "Tout", ar: "الكل", ru: "Все", de: "Alle", pt: "Todos" },
  "orders.refresh": { en: "Refresh", he: "רענון", es: "Actualizar", fr: "Actualiser", ar: "تحديث", ru: "Обновить", de: "Aktualisieren", pt: "Atualizar" },
  "orders.loadFailed": { en: "Couldn't load. Check your connection.", he: "לא ניתן לטעון. בדקו את החיבור.", es: "No se pudo cargar. Revisa tu conexión.", fr: "Chargement impossible. Vérifiez votre connexion.", ar: "تعذّر التحميل. تحقق من اتصالك.", ru: "Не удалось загрузить. Проверьте подключение.", de: "Laden fehlgeschlagen. Prüfe deine Verbindung.", pt: "Não foi possível carregar. Verifique sua conexão." },
  "orders.retry": { en: "Retry", he: "ניסיון חוזר", es: "Reintentar", fr: "Réessayer", ar: "إعادة المحاولة", ru: "Повторить", de: "Erneut versuchen", pt: "Tentar de novo" },
  "orders.loadMore": { en: "Show more", he: "הצגת עוד", es: "Ver más", fr: "Afficher plus", ar: "عرض المزيد", ru: "Показать ещё", de: "Mehr anzeigen", pt: "Ver mais" },
  "orders.empty.ordersTitle": { en: "No orders here", he: "אין כאן הזמנות", es: "No hay pedidos aquí", fr: "Aucune commande ici", ar: "لا توجد طلبات هنا", ru: "Здесь нет заказов", de: "Hier gibt es keine Bestellungen", pt: "Nenhum pedido aqui" },
  "orders.empty.ordersBody": { en: "Orders from your customers appear here.", he: "הזמנות של הלקוחות שלכם יופיעו כאן.", es: "Aquí aparecen los pedidos de tus clientes.", fr: "Les commandes de vos clients apparaissent ici.", ar: "تظهر طلبات عملائك هنا.", ru: "Здесь появятся заказы ваших клиентов.", de: "Hier erscheinen die Bestellungen deiner Kunden.", pt: "Os pedidos dos seus clientes aparecem aqui." },
  "orders.empty.reservationsTitle": { en: "No reservations here", he: "אין כאן שריונים", es: "No hay reservas aquí", fr: "Aucune réservation ici", ar: "لا توجد حجوزات هنا", ru: "Здесь нет броней", de: "Hier gibt es keine Reservierungen", pt: "Nenhuma reserva aqui" },
  "orders.empty.reservationsBody": { en: "Booking requests from your customers appear here.", he: "בקשות שריון של הלקוחות שלכם יופיעו כאן.", es: "Aquí aparecen las solicitudes de reserva de tus clientes.", fr: "Les demandes de réservation de vos clients apparaissent ici.", ar: "تظهر طلبات الحجز من عملائك هنا.", ru: "Здесь появятся запросы на бронь от клиентов.", de: "Hier erscheinen die Reservierungsanfragen deiner Kunden.", pt: "Os pedidos de reserva dos seus clientes aparecem aqui." },
  "orders.empty.historyOrders": { en: "No orders yet", he: "עדיין אין הזמנות", es: "Aún no hay pedidos", fr: "Pas encore de commandes", ar: "لا توجد طلبات بعد", ru: "Заказов пока нет", de: "Noch keine Bestellungen", pt: "Nenhum pedido ainda" },
  "orders.empty.historyReservations": { en: "No reservations yet", he: "עדיין אין שריונים", es: "Aún no hay reservas", fr: "Pas encore de réservations", ar: "لا توجد حجوزات بعد", ru: "Броней пока нет", de: "Noch keine Reservierungen", pt: "Nenhuma reserva ainda" },
  "orders.empty.historyBody": { en: "What you order or book from businesses on Gocha appears here.", he: "מה שתזמינו או תשריינו מעסקים ב-Gocha יופיע כאן.", es: "Aquí aparece lo que pides o reservas a negocios en Gocha.", fr: "Ce que vous commandez ou réservez auprès d'entreprises sur Gocha apparaît ici.", ar: "يظهر هنا ما تطلبه أو تحجزه من الأنشطة التجارية على Gocha.", ru: "Здесь появится то, что вы заказываете или бронируете у компаний в Gocha.", de: "Was du bei Unternehmen auf Gocha bestellst oder buchst, erscheint hier.", pt: "O que você pede ou reserva com empresas no Gocha aparece aqui." },
  "orders.moreItems": { en: "+{count} more", he: "+{count} נוספים", es: "+{count} más", fr: "+{count} de plus", ar: "+{count} أخرى", ru: "ещё {count}", de: "+{count} weitere", pt: "+{count} a mais" },
  "orders.number": { en: "Order #{id}", he: "הזמנה #{id}", es: "Pedido n.º {id}", fr: "Commande n° {id}", ar: "الطلب رقم {id}", ru: "Заказ №{id}", de: "Bestellung #{id}", pt: "Pedido nº {id}" },
  "orders.reservationNumber": { en: "Reservation #{id}", he: "שריון #{id}", es: "Reserva n.º {id}", fr: "Réservation n° {id}", ar: "الحجز رقم {id}", ru: "Бронь №{id}", de: "Reservierung #{id}", pt: "Reserva nº {id}" },
  "orders.customerUnknown": { en: "Deleted account", he: "חשבון שנמחק", es: "Cuenta eliminada", fr: "Compte supprimé", ar: "حساب محذوف", ru: "Удалённый аккаунт", de: "Gelöschtes Konto", pt: "Conta excluída" },
  "orders.businessUnknown": { en: "Business no longer listed", he: "העסק כבר לא מופיע", es: "El negocio ya no aparece", fr: "Entreprise retirée", ar: "النشاط لم يعد مدرجًا", ru: "Компания больше не в каталоге", de: "Unternehmen nicht mehr gelistet", pt: "Empresa não está mais listada" },
  "orders.party": { en: "Party of {count}", he: "{count} אנשים", es: "{count} personas", fr: "{count} personnes", ar: "{count} أشخاص", ru: "Гостей: {count}", de: "{count} Personen", pt: "{count} pessoas" },
  "orders.minutes": { en: "{count} min", he: "{count} דק׳", es: "{count} min", fr: "{count} min", ar: "{count} دقيقة", ru: "{count} мин", de: "{count} Min.", pt: "{count} min" },
  "orders.free": { en: "Free", he: "חינם", es: "Gratis", fr: "Gratuit", ar: "مجاني", ru: "Бесплатно", de: "Kostenlos", pt: "Grátis" },
  "orders.openHint": { en: "Opens the details", he: "פתיחת הפרטים", es: "Abre los detalles", fr: "Ouvre les détails", ar: "يفتح التفاصيل", ru: "Открывает подробности", de: "Öffnet die Details", pt: "Abre os detalhes" },

  // Order statuses
  "orders.status.draft": { en: "Draft", he: "טיוטה", es: "Borrador", fr: "Brouillon", ar: "مسودة", ru: "Черновик", de: "Entwurf", pt: "Rascunho" },
  "orders.status.awaiting_payment": { en: "Awaiting payment", he: "ממתינה לתשלום", es: "Pendiente de pago", fr: "En attente de paiement", ar: "بانتظار الدفع", ru: "Ждёт оплаты", de: "Zahlung ausstehend", pt: "Aguardando pagamento" },
  "orders.status.paid": { en: "New", he: "חדשה", es: "Nuevo", fr: "Nouvelle", ar: "جديد", ru: "Новый", de: "Neu", pt: "Novo" },
  "orders.status.received": { en: "Received", he: "התקבלה", es: "Recibido", fr: "Reçue", ar: "مستلم", ru: "Принят", de: "Angenommen", pt: "Recebido" },
  "orders.status.preparing": { en: "Preparing", he: "בהכנה", es: "En preparación", fr: "En préparation", ar: "قيد التحضير", ru: "Готовится", de: "In Vorbereitung", pt: "Em preparo" },
  "orders.status.out_for_delivery": { en: "Out for delivery", he: "במשלוח", es: "En reparto", fr: "En livraison", ar: "قيد التوصيل", ru: "В доставке", de: "Unterwegs", pt: "Saiu para entrega" },
  "orders.status.ready": { en: "Ready for pickup", he: "מוכנה לאיסוף", es: "Listo para recoger", fr: "Prête à retirer", ar: "جاهز للاستلام", ru: "Готов к выдаче", de: "Abholbereit", pt: "Pronto para retirada" },
  "orders.status.delivered": { en: "Delivered", he: "נמסרה", es: "Entregado", fr: "Livrée", ar: "تم التوصيل", ru: "Доставлен", de: "Geliefert", pt: "Entregue" },
  "orders.status.completed": { en: "Completed", he: "הושלמה", es: "Completado", fr: "Terminée", ar: "مكتمل", ru: "Выполнен", de: "Abgeschlossen", pt: "Concluído" },
  "orders.status.cancelled": { en: "Cancelled", he: "בוטלה", es: "Cancelado", fr: "Annulée", ar: "ملغى", ru: "Отменён", de: "Storniert", pt: "Cancelado" },
  "orders.status.expired": { en: "Expired", he: "פג תוקף", es: "Caducado", fr: "Expirée", ar: "منتهي", ru: "Истёк", de: "Abgelaufen", pt: "Expirado" },
  "orders.status.refunded": { en: "Refunded", he: "הוחזר", es: "Reembolsado", fr: "Remboursée", ar: "مسترد", ru: "Возвращён", de: "Erstattet", pt: "Reembolsado" },

  // Reservation statuses
  "orders.rstatus.requested": { en: "Requested", he: "התבקש", es: "Solicitada", fr: "Demandée", ar: "مطلوب", ru: "Запрошена", de: "Angefragt", pt: "Solicitada" },
  "orders.rstatus.confirmed": { en: "Confirmed", he: "אושר", es: "Confirmada", fr: "Confirmée", ar: "مؤكد", ru: "Подтверждена", de: "Bestätigt", pt: "Confirmada" },
  "orders.rstatus.declined": { en: "Declined", he: "נדחה", es: "Rechazada", fr: "Refusée", ar: "مرفوض", ru: "Отклонена", de: "Abgelehnt", pt: "Recusada" },
  "orders.rstatus.completed": { en: "Completed", he: "הושלם", es: "Completada", fr: "Terminée", ar: "مكتمل", ru: "Завершена", de: "Abgeschlossen", pt: "Concluída" },
  "orders.rstatus.no_show": { en: "No-show", he: "לא הגיע", es: "No se presentó", fr: "Absent", ar: "لم يحضر", ru: "Неявка", de: "Nicht erschienen", pt: "Não compareceu" },
  "orders.rstatus.cancelled": { en: "Cancelled", he: "בוטל", es: "Cancelada", fr: "Annulée", ar: "ملغى", ru: "Отменена", de: "Storniert", pt: "Cancelada" },

  // One-tap steps (business)
  "orders.step.received": { en: "Mark received", he: "סימון כהתקבלה", es: "Marcar como recibido", fr: "Marquer comme reçue", ar: "تحديد كمستلم", ru: "Отметить как принятый", de: "Als angenommen markieren", pt: "Marcar como recebido" },
  "orders.step.preparing": { en: "Start preparing", he: "התחלת הכנה", es: "Empezar a preparar", fr: "Commencer la préparation", ar: "بدء التحضير", ru: "Начать готовить", de: "Zubereitung starten", pt: "Começar o preparo" },
  "orders.step.out_for_delivery": { en: "Out for delivery", he: "יצאה למשלוח", es: "Salió a reparto", fr: "Partie en livraison", ar: "خرج للتوصيل", ru: "Передан в доставку", de: "Unterwegs", pt: "Saiu para entrega" },
  "orders.step.ready": { en: "Ready for pickup", he: "מוכנה לאיסוף", es: "Listo para recoger", fr: "Prête à retirer", ar: "جاهز للاستلام", ru: "Готов к выдаче", de: "Abholbereit", pt: "Pronto para retirada" },
  "orders.step.delivered": { en: "Mark delivered", he: "סימון כנמסרה", es: "Marcar como entregado", fr: "Marquer comme livrée", ar: "تحديد كتم التوصيل", ru: "Отметить как доставленный", de: "Als geliefert markieren", pt: "Marcar como entregue" },
  "orders.step.completed": { en: "Mark completed", he: "סימון כהושלמה", es: "Marcar como completado", fr: "Marquer comme terminée", ar: "تحديد كمكتمل", ru: "Отметить как выполненный", de: "Als abgeschlossen markieren", pt: "Marcar como concluído" },
  "orders.rstep.confirmed": { en: "Confirm", he: "אישור", es: "Confirmar", fr: "Confirmer", ar: "تأكيد", ru: "Подтвердить", de: "Bestätigen", pt: "Confirmar" },
  "orders.rstep.declined": { en: "Decline", he: "דחייה", es: "Rechazar", fr: "Refuser", ar: "رفض", ru: "Отклонить", de: "Ablehnen", pt: "Recusar" },
  "orders.rstep.completed": { en: "Mark completed", he: "סימון כהושלם", es: "Marcar como completada", fr: "Marquer comme terminée", ar: "تحديد كمكتمل", ru: "Отметить как завершённую", de: "Als abgeschlossen markieren", pt: "Marcar como concluída" },
  "orders.rstep.no_show": { en: "Mark no-show", he: "סימון כלא הגיע", es: "Marcar como no presentado", fr: "Marquer comme absent", ar: "تحديد كلم يحضر", ru: "Отметить неявку", de: "Als nicht erschienen markieren", pt: "Marcar como não compareceu" },
  "orders.waitingPayment": { en: "Waiting for the customer's payment before you can confirm.", he: "ממתינים לתשלום הלקוח לפני שאפשר לאשר.", es: "Esperando el pago del cliente para poder confirmar.", fr: "En attente du paiement du client avant de pouvoir confirmer.", ar: "بانتظار دفع العميل قبل أن تتمكن من التأكيد.", ru: "Ждём оплату клиента, после этого можно подтвердить.", de: "Warte auf die Zahlung des Kunden, bevor du bestätigen kannst.", pt: "Aguardando o pagamento do cliente para poder confirmar." },
  "orders.notStarted": { en: "Mark completed and Mark no-show are available once the booking has started.", he: "״הושלם״ ו״לא הגיע״ זמינים אחרי שהשריון התחיל.", es: "Completada y No se presentó estarán disponibles cuando empiece la reserva.", fr: "Terminée et Absent sont disponibles une fois la réservation commencée.", ar: "يتاح «مكتمل» و«لم يحضر» بعد بدء موعد الحجز.", ru: "«Завершена» и «Неявка» доступны после начала брони.", de: "Abgeschlossen und Nicht erschienen gibt es, sobald der Termin begonnen hat.", pt: "Concluída e Não compareceu ficam disponíveis quando a reserva começar." },

  // Cancel and decline
  "orders.cancelOrder": { en: "Cancel order", he: "ביטול הזמנה", es: "Cancelar pedido", fr: "Annuler la commande", ar: "إلغاء الطلب", ru: "Отменить заказ", de: "Bestellung stornieren", pt: "Cancelar pedido" },
  "orders.cancelReservation": { en: "Cancel reservation", he: "ביטול שריון", es: "Cancelar reserva", fr: "Annuler la réservation", ar: "إلغاء الحجز", ru: "Отменить бронь", de: "Reservierung stornieren", pt: "Cancelar reserva" },
  "orders.cancelTitle": { en: "Cancel this order?", he: "לבטל את ההזמנה?", es: "¿Cancelar este pedido?", fr: "Annuler cette commande ?", ar: "إلغاء هذا الطلب؟", ru: "Отменить этот заказ?", de: "Diese Bestellung stornieren?", pt: "Cancelar este pedido?" },
  "orders.cancelReservationTitle": { en: "Cancel this reservation?", he: "לבטל את השריון?", es: "¿Cancelar esta reserva?", fr: "Annuler cette réservation ?", ar: "إلغاء هذا الحجز؟", ru: "Отменить эту бронь?", de: "Diese Reservierung stornieren?", pt: "Cancelar esta reserva?" },
  "orders.declineTitle": { en: "Decline this request?", he: "לדחות את הבקשה?", es: "¿Rechazar esta solicitud?", fr: "Refuser cette demande ?", ar: "رفض هذا الطلب؟", ru: "Отклонить этот запрос?", de: "Diese Anfrage ablehnen?", pt: "Recusar esta solicitação?" },
  "orders.refundNote": { en: "The customer will be refunded when payments are live.", he: "הלקוח יקבל החזר כשהתשלומים יופעלו.", es: "Se reembolsará al cliente cuando los pagos estén activos.", fr: "Le client sera remboursé lorsque les paiements seront actifs.", ar: "سيُرد المبلغ إلى العميل عند تفعيل المدفوعات.", ru: "Клиенту вернут деньги, когда платежи заработают.", de: "Der Kunde erhält eine Erstattung, sobald Zahlungen aktiv sind.", pt: "O cliente será reembolsado quando os pagamentos estiverem ativos." },
  "orders.unpaidNote": { en: "The customer hasn't paid, so there is nothing to refund.", he: "הלקוח עדיין לא שילם, אז אין מה להחזיר.", es: "El cliente no ha pagado, así que no hay nada que reembolsar.", fr: "Le client n'a pas payé, il n'y a donc rien à rembourser.", ar: "لم يدفع العميل، لذا لا يوجد ما يُرد.", ru: "Клиент ещё не платил, возвращать нечего.", de: "Der Kunde hat nicht bezahlt, es gibt also nichts zu erstatten.", pt: "O cliente não pagou, então não há nada a reembolsar." },
  "orders.customerSees": { en: "The customer will see the new status.", he: "הלקוח יראה את הסטטוס החדש.", es: "El cliente verá el nuevo estado.", fr: "Le client verra le nouveau statut.", ar: "سيرى العميل الحالة الجديدة.", ru: "Клиент увидит новый статус.", de: "Der Kunde sieht den neuen Status.", pt: "O cliente verá o novo status." },
  "orders.choice.unpaid": { en: "Cancel order", he: "ביטול הזמנה", es: "Cancelar pedido", fr: "Annuler la commande", ar: "إلغاء الطلب", ru: "Отменить заказ", de: "Bestellung stornieren", pt: "Cancelar pedido" },
  "orders.choice.refund": { en: "Cancel and refund", he: "ביטול והחזר", es: "Cancelar y reembolsar", fr: "Annuler et rembourser", ar: "إلغاء ورد المبلغ", ru: "Отменить с возвратом", de: "Stornieren und erstatten", pt: "Cancelar e reembolsar" },
  "orders.choice.notCollected": { en: "Customer didn't collect", he: "הלקוח לא אסף", es: "El cliente no lo recogió", fr: "Le client n'est pas venu", ar: "لم يستلم العميل الطلب", ru: "Клиент не забрал", de: "Kunde hat nicht abgeholt", pt: "O cliente não retirou" },
  "orders.choice.deliveryFailed": { en: "Delivery failed", he: "המשלוח נכשל", es: "La entrega falló", fr: "Livraison impossible", ar: "فشل التوصيل", ru: "Доставка не удалась", de: "Lieferung gescheitert", pt: "A entrega falhou" },
  "orders.keepPaymentNote": { en: "“{choice}” cancels without a refund: you keep the payment.", he: "״{choice}״ מבטל בלי החזר: התשלום נשאר אצלכם.", es: "«{choice}» cancela sin reembolso: te quedas con el pago.", fr: "« {choice} » annule sans remboursement : vous gardez le paiement.", ar: "«{choice}» يلغي دون رد المبلغ: تحتفظ بالدفعة.", ru: "«{choice}» отменяет без возврата: оплата остаётся у вас.", de: "„{choice}“ storniert ohne Erstattung: Du behältst die Zahlung.", pt: "“{choice}” cancela sem reembolso: você fica com o pagamento." },
  "orders.keep": { en: "Keep it", he: "להשאיר", es: "Mantener", fr: "Conserver", ar: "إبقاء", ru: "Оставить", de: "Behalten", pt: "Manter" },
  "orders.customerCancelTitle": { en: "Cancel your order?", he: "לבטל את ההזמנה שלכם?", es: "¿Cancelar tu pedido?", fr: "Annuler votre commande ?", ar: "إلغاء طلبك؟", ru: "Отменить ваш заказ?", de: "Deine Bestellung stornieren?", pt: "Cancelar seu pedido?" },
  "orders.customerCancelBody": { en: "The business will see that you cancelled.", he: "העסק יראה שביטלתם.", es: "El negocio verá que cancelaste.", fr: "L'entreprise verra que vous avez annulé.", ar: "سيرى النشاط أنك ألغيت.", ru: "Компания увидит, что вы отменили.", de: "Das Unternehmen sieht, dass du storniert hast.", pt: "A empresa verá que você cancelou." },
  "orders.customerCancelReservationTitle": { en: "Cancel your reservation?", he: "לבטל את השריון שלכם?", es: "¿Cancelar tu reserva?", fr: "Annuler votre réservation ?", ar: "إلغاء حجزك؟", ru: "Отменить вашу бронь?", de: "Deine Reservierung stornieren?", pt: "Cancelar sua reserva?" },
  "orders.customerLateCancelNote": { en: "It's already confirmed, so the business decides about a refund.", he: "השריון כבר אושר, לכן העסק מחליט לגבי החזר.", es: "Ya está confirmada, así que el negocio decide sobre el reembolso.", fr: "Elle est déjà confirmée : l'entreprise décide du remboursement.", ar: "تم التأكيد بالفعل، لذا يقرر النشاط بشأن رد المبلغ.", ru: "Бронь уже подтверждена, поэтому о возврате решает компания.", de: "Sie ist schon bestätigt, daher entscheidet das Unternehmen über eine Erstattung.", pt: "Já está confirmada, então a empresa decide sobre o reembolso." },
  "orders.conflict": { en: "This changed in the meantime. Showing the latest.", he: "משהו השתנה בינתיים. מוצג המצב העדכני.", es: "Esto cambió mientras tanto. Se muestra lo más reciente.", fr: "Cela a changé entre-temps. Voici la dernière version.", ar: "تغيّر هذا في الأثناء. يُعرض الأحدث.", ru: "Тем временем что-то изменилось. Показываем актуальное.", de: "Das hat sich inzwischen geändert. Hier ist der aktuelle Stand.", pt: "Isso mudou enquanto isso. Mostrando o mais recente." },
  "orders.actionFailed": { en: "Couldn't update. Try again.", he: "לא ניתן לעדכן. נסו שוב.", es: "No se pudo actualizar. Inténtalo de nuevo.", fr: "Mise à jour impossible. Réessayez.", ar: "تعذّر التحديث. حاول مرة أخرى.", ru: "Не удалось обновить. Попробуйте ещё раз.", de: "Aktualisierung fehlgeschlagen. Versuche es erneut.", pt: "Não foi possível atualizar. Tente de novo." },

  // Detail
  "orders.detailTitle": { en: "Order", he: "הזמנה", es: "Pedido", fr: "Commande", ar: "الطلب", ru: "Заказ", de: "Bestellung", pt: "Pedido" },
  "orders.reservationTitle": { en: "Reservation", he: "שריון", es: "Reserva", fr: "Réservation", ar: "الحجز", ru: "Бронь", de: "Reservierung", pt: "Reserva" },
  "orders.section.items": { en: "Items", he: "פריטים", es: "Artículos", fr: "Articles", ar: "العناصر", ru: "Позиции", de: "Artikel", pt: "Itens" },
  "orders.section.details": { en: "Details", he: "פרטים", es: "Detalles", fr: "Détails", ar: "التفاصيل", ru: "Подробности", de: "Details", pt: "Detalhes" },
  "orders.section.history": { en: "Status history", he: "היסטוריית סטטוס", es: "Historial de estados", fr: "Historique des statuts", ar: "سجل الحالة", ru: "История статусов", de: "Statusverlauf", pt: "Histórico de status" },
  "orders.total": { en: "Total", he: "סה״כ", es: "Total", fr: "Total", ar: "الإجمالي", ru: "Итого", de: "Gesamt", pt: "Total" },
  "orders.customer": { en: "Customer", he: "לקוח", es: "Cliente", fr: "Client", ar: "العميل", ru: "Клиент", de: "Kunde", pt: "Cliente" },
  "orders.business": { en: "Business", he: "עסק", es: "Negocio", fr: "Entreprise", ar: "النشاط", ru: "Компания", de: "Unternehmen", pt: "Empresa" },
  "orders.placed": { en: "Placed", he: "בוצעה", es: "Realizado", fr: "Passée le", ar: "تاريخ الطلب", ru: "Оформлен", de: "Aufgegeben", pt: "Feito em" },
  "orders.fulfilment": { en: "Fulfilment", he: "אופן קבלה", es: "Entrega", fr: "Mode de remise", ar: "طريقة الاستلام", ru: "Получение", de: "Übergabe", pt: "Entrega" },
  "orders.delivery": { en: "Delivery", he: "משלוח", es: "A domicilio", fr: "Livraison", ar: "توصيل", ru: "Доставка", de: "Lieferung", pt: "Entrega" },
  "orders.pickup": { en: "Pickup", he: "איסוף עצמי", es: "Recogida", fr: "Retrait", ar: "استلام", ru: "Самовывоз", de: "Abholung", pt: "Retirada" },
  "orders.address": { en: "Address", he: "כתובת", es: "Dirección", fr: "Adresse", ar: "العنوان", ru: "Адрес", de: "Adresse", pt: "Endereço" },
  "orders.pickupNote": { en: "Pickup note", he: "הערה לאיסוף", es: "Nota de recogida", fr: "Note de retrait", ar: "ملاحظة الاستلام", ru: "Комментарий к самовывозу", de: "Abholhinweis", pt: "Nota de retirada" },
  "orders.note": { en: "Note", he: "הערה", es: "Nota", fr: "Note", ar: "ملاحظة", ru: "Комментарий", de: "Notiz", pt: "Observação" },
  "orders.when": { en: "When", he: "מתי", es: "Cuándo", fr: "Quand", ar: "الموعد", ru: "Когда", de: "Wann", pt: "Quando" },
  "orders.service": { en: "Service", he: "שירות", es: "Servicio", fr: "Prestation", ar: "الخدمة", ru: "Услуга", de: "Leistung", pt: "Serviço" },
  "orders.partySize": { en: "Party size", he: "מספר אנשים", es: "Personas", fr: "Nombre de personnes", ar: "عدد الأشخاص", ru: "Гостей", de: "Personen", pt: "Pessoas" },
  "orders.payment": { en: "Payment", he: "תשלום", es: "Pago", fr: "Paiement", ar: "الدفع", ru: "Оплата", de: "Zahlung", pt: "Pagamento" },
  "orders.paymentNone": { en: "No payment in the app", he: "ללא תשלום באפליקציה", es: "Sin pago en la app", fr: "Pas de paiement dans l'app", ar: "لا دفع داخل التطبيق", ru: "Без оплаты в приложении", de: "Keine Zahlung in der App", pt: "Sem pagamento no app" },
  "orders.paymentPaid": { en: "Paid", he: "שולם", es: "Pagado", fr: "Payé", ar: "مدفوع", ru: "Оплачено", de: "Bezahlt", pt: "Pago" },
  "orders.paymentDue": { en: "Not paid yet", he: "עדיין לא שולם", es: "Aún sin pagar", fr: "Pas encore payé", ar: "لم يُدفع بعد", ru: "Ещё не оплачено", de: "Noch nicht bezahlt", pt: "Ainda não pago" },
  "orders.refundRequested": { en: "Refund requested. The customer will be refunded when payments are live.", he: "התבקש החזר. הלקוח יקבל החזר כשהתשלומים יופעלו.", es: "Reembolso solicitado. Se reembolsará al cliente cuando los pagos estén activos.", fr: "Remboursement demandé. Le client sera remboursé lorsque les paiements seront actifs.", ar: "طُلب رد المبلغ. سيُرد إلى العميل عند تفعيل المدفوعات.", ru: "Запрошен возврат. Клиенту вернут деньги, когда платежи заработают.", de: "Erstattung angefordert. Der Kunde erhält sie, sobald Zahlungen aktiv sind.", pt: "Reembolso solicitado. O cliente será reembolsado quando os pagamentos estiverem ativos." },
  "orders.refundRequestedCustomer": { en: "A refund was requested. You'll be refunded when payments are live.", he: "התבקש החזר. תקבלו החזר כשהתשלומים יופעלו.", es: "Se solicitó un reembolso. Se te reembolsará cuando los pagos estén activos.", fr: "Un remboursement a été demandé. Vous serez remboursé lorsque les paiements seront actifs.", ar: "طُلب رد المبلغ. سيُرد إليك عند تفعيل المدفوعات.", ru: "Запрошен возврат. Деньги вернутся, когда платежи заработают.", de: "Eine Erstattung wurde angefordert. Du erhältst sie, sobald Zahlungen aktiv sind.", pt: "Um reembolso foi solicitado. Você será reembolsado quando os pagamentos estiverem ativos." },
  "orders.options": { en: "Options: {list}", he: "אפשרויות: {list}", es: "Opciones: {list}", fr: "Options : {list}", ar: "الخيارات: {list}", ru: "Опции: {list}", de: "Optionen: {list}", pt: "Opções: {list}" },

  // History
  "orders.actor.customer": { en: "Customer", he: "לקוח", es: "Cliente", fr: "Client", ar: "العميل", ru: "Клиент", de: "Kunde", pt: "Cliente" },
  "orders.actor.business": { en: "Business", he: "עסק", es: "Negocio", fr: "Entreprise", ar: "النشاط", ru: "Компания", de: "Unternehmen", pt: "Empresa" },
  "orders.actor.system": { en: "Automatic", he: "אוטומטי", es: "Automático", fr: "Automatique", ar: "تلقائي", ru: "Автоматически", de: "Automatisch", pt: "Automático" },
  "orders.actor.you": { en: "You", he: "את/ה", es: "Tú", fr: "Vous", ar: "أنت", ru: "Вы", de: "Du", pt: "Você" },
  "orders.reason.payment_window_passed": { en: "Payment time ran out", he: "זמן התשלום נגמר", es: "Se acabó el tiempo para pagar", fr: "Délai de paiement dépassé", ar: "انتهت مهلة الدفع", ru: "Время на оплату истекло", de: "Zahlungsfrist abgelaufen", pt: "O prazo de pagamento acabou" },
  "orders.reason.unanswered": { en: "No answer before the start time", he: "לא התקבלה תשובה לפני שעת ההתחלה", es: "Sin respuesta antes de la hora de inicio", fr: "Pas de réponse avant l'heure de début", ar: "لا رد قبل موعد البدء", ru: "Нет ответа до начала", de: "Keine Antwort vor Beginn", pt: "Sem resposta antes do horário de início" },
  "orders.reason.business_deleted": { en: "The business was removed", he: "העסק הוסר", es: "Se eliminó el negocio", fr: "L'entreprise a été supprimée", ar: "تمت إزالة النشاط", ru: "Компания удалена", de: "Das Unternehmen wurde entfernt", pt: "A empresa foi removida" },
  "orders.reason.customer_deleted": { en: "The customer's account was deleted", he: "חשבון הלקוח נמחק", es: "Se eliminó la cuenta del cliente", fr: "Le compte du client a été supprimé", ar: "تم حذف حساب العميل", ru: "Аккаунт клиента удалён", de: "Das Kundenkonto wurde gelöscht", pt: "A conta do cliente foi excluída" },
  "orders.reason.late_payment": { en: "Paid after it closed: refund requested", he: "שולם אחרי הסגירה: התבקש החזר", es: "Pagado tras el cierre: reembolso solicitado", fr: "Payé après la clôture : remboursement demandé", ar: "دُفع بعد الإغلاق: طُلب رد المبلغ", ru: "Оплачено после закрытия: запрошен возврат", de: "Nach Abschluss bezahlt: Erstattung angefordert", pt: "Pago depois de encerrado: reembolso solicitado" },
  "orders.reason.nothing_to_pay": { en: "Nothing to pay", he: "אין מה לשלם", es: "Nada que pagar", fr: "Rien à payer", ar: "لا شيء للدفع", ru: "Нечего оплачивать", de: "Nichts zu bezahlen", pt: "Nada a pagar" },
  "orders.reason.dispute_lost": { en: "Payment disputed", he: "התשלום נוי במחלוקת", es: "Pago disputado", fr: "Paiement contesté", ar: "تم الاعتراض على الدفع", ru: "Платёж оспорен", de: "Zahlung angefochten", pt: "Pagamento contestado" },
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
