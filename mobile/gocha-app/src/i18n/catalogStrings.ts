/**
 * Words for the business catalog (3-09): the owner's catalog editor and the
 * catalog section on the public business page. Kept apart from strings.ts so
 * parallel Phase 3 work does not edit the same dictionaries; `translate()`
 * reads it after chatStrings.ts. One entry per key with every language side by
 * side; a missing language falls back to English. `{name}`-style placeholders
 * are filled by the caller with `.replace`.
 */
import type { AppLanguageCode } from './languages';

type Translations = { en: string } & Partial<Record<AppLanguageCode, string>>;

const STRINGS = {
  // Entry points
  "catalog.title": { en: "Catalog", he: "קטלוג", es: "Catálogo", fr: "Catalogue", ar: "الكتالوج", ru: "Каталог", de: "Katalog", pt: "Catálogo" },
  "catalog.settingsRow": { en: "Catalog", he: "קטלוג", es: "Catálogo", fr: "Catalogue", ar: "الكتالوج", ru: "Каталог", de: "Katalog", pt: "Catálogo" },
  "catalog.settingsRowHint": { en: "Products and services of {name}", he: "המוצרים והשירותים של {name}", es: "Productos y servicios de {name}", fr: "Produits et services de {name}", ar: "منتجات وخدمات {name}", ru: "Товары и услуги: {name}", de: "Produkte und Leistungen von {name}", pt: "Produtos e serviços de {name}" },

  // Editor list
  "catalog.intro": { en: "What you sell. Customers see available items on your business page once the listing is approved.", he: "מה שאתם מוכרים. לקוחות רואים פריטים זמינים בדף העסק אחרי שהרישום מאושר.", es: "Lo que vendes. Los clientes ven los artículos disponibles en la página de tu empresa cuando se aprueba la ficha.", fr: "Ce que vous vendez. Les clients voient les articles disponibles sur la page de votre entreprise une fois la fiche approuvée.", ar: "ما تبيعه. يرى العملاء العناصر المتاحة في صفحة نشاطك بعد اعتماد القائمة.", ru: "То, что вы продаёте. Клиенты видят доступные позиции на странице компании после одобрения объявления.", de: "Was du verkaufst. Kunden sehen verfügbare Artikel auf deiner Firmenseite, sobald der Eintrag freigegeben ist.", pt: "O que você vende. Os clientes veem os itens disponíveis na página da empresa depois que o anúncio é aprovado." },
  "catalog.add": { en: "Add item", he: "הוספת פריט", es: "Añadir artículo", fr: "Ajouter un article", ar: "إضافة عنصر", ru: "Добавить позицию", de: "Artikel hinzufügen", pt: "Adicionar item" },
  "catalog.emptyTitle": { en: "No items yet", he: "עדיין אין פריטים", es: "Aún no hay artículos", fr: "Aucun article pour l'instant", ar: "لا توجد عناصر بعد", ru: "Позиций пока нет", de: "Noch keine Artikel", pt: "Nenhum item ainda" },
  "catalog.emptyBody": { en: "Add the products or services you sell, with prices and options.", he: "הוסיפו את המוצרים או השירותים שאתם מוכרים, עם מחירים ואפשרויות.", es: "Añade los productos o servicios que vendes, con precios y opciones.", fr: "Ajoutez les produits ou services que vous vendez, avec prix et options.", ar: "أضف المنتجات أو الخدمات التي تبيعها مع الأسعار والخيارات.", ru: "Добавьте товары или услуги с ценами и вариантами.", de: "Füge die Produkte oder Leistungen hinzu, die du verkaufst, mit Preisen und Optionen.", pt: "Adicione os produtos ou serviços que você vende, com preços e opções." },
  "catalog.loadFailed": { en: "Couldn't load the catalog.", he: "לא ניתן לטעון את הקטלוג.", es: "No se pudo cargar el catálogo.", fr: "Impossible de charger le catalogue.", ar: "تعذّر تحميل الكتالوج.", ru: "Не удалось загрузить каталог.", de: "Katalog konnte nicht geladen werden.", pt: "Não foi possível carregar o catálogo." },
  "catalog.saveFailed": { en: "Couldn't save. Try again.", he: "לא ניתן לשמור. נסו שוב.", es: "No se pudo guardar. Inténtalo de nuevo.", fr: "Enregistrement impossible. Réessayez.", ar: "تعذّر الحفظ. حاول مرة أخرى.", ru: "Не удалось сохранить. Попробуйте ещё раз.", de: "Speichern fehlgeschlagen. Versuche es erneut.", pt: "Não foi possível salvar. Tente de novo." },
  "catalog.retry": { en: "Retry", he: "ניסיון חוזר", es: "Reintentar", fr: "Réessayer", ar: "إعادة المحاولة", ru: "Повторить", de: "Erneut versuchen", pt: "Tentar de novo" },
  "catalog.reorder": { en: "Reorder", he: "שינוי סדר", es: "Reordenar", fr: "Réorganiser", ar: "إعادة الترتيب", ru: "Порядок", de: "Sortieren", pt: "Reordenar" },
  "catalog.done": { en: "Done", he: "סיום", es: "Listo", fr: "Terminé", ar: "تم", ru: "Готово", de: "Fertig", pt: "Concluído" },
  "catalog.moveUp": { en: "Move {name} up", he: "הזזת {name} למעלה", es: "Subir {name}", fr: "Monter {name}", ar: "نقل {name} لأعلى", ru: "Поднять «{name}»", de: "{name} nach oben", pt: "Mover {name} para cima" },
  "catalog.moveDown": { en: "Move {name} down", he: "הזזת {name} למטה", es: "Bajar {name}", fr: "Descendre {name}", ar: "نقل {name} لأسفل", ru: "Опустить «{name}»", de: "{name} nach unten", pt: "Mover {name} para baixo" },
  "catalog.availableFor": { en: "{name} available", he: "{name} זמין", es: "{name} disponible", fr: "{name} disponible", ar: "{name} متاح", ru: "«{name}» доступно", de: "{name} verfügbar", pt: "{name} disponível" },
  "catalog.hidden": { en: "Hidden", he: "מוסתר", es: "Oculto", fr: "Masqué", ar: "مخفي", ru: "Скрыто", de: "Ausgeblendet", pt: "Oculto" },
  "catalog.soldOut": { en: "Sold out", he: "אזל", es: "Agotado", fr: "Épuisé", ar: "نفدت الكمية", ru: "Нет в наличии", de: "Ausverkauft", pt: "Esgotado" },
  "catalog.inStock": { en: "{count} in stock", he: "{count} במלאי", es: "{count} en stock", fr: "{count} en stock", ar: "{count} في المخزون", ru: "В наличии: {count}", de: "{count} auf Lager", pt: "{count} em estoque" },
  "catalog.minutes": { en: "{count} min", he: "{count} דק׳", es: "{count} min", fr: "{count} min", ar: "{count} دقيقة", ru: "{count} мин", de: "{count} Min.", pt: "{count} min" },
  "catalog.service": { en: "Service", he: "שירות", es: "Servicio", fr: "Service", ar: "خدمة", ru: "Услуга", de: "Leistung", pt: "Serviço" },
  "catalog.currencyNote": { en: "All prices are in {currency}.", he: "כל המחירים ב-{currency}.", es: "Todos los precios están en {currency}.", fr: "Tous les prix sont en {currency}.", ar: "جميع الأسعار بعملة {currency}.", ru: "Все цены в {currency}.", de: "Alle Preise in {currency}.", pt: "Todos os preços em {currency}." },
  "catalog.limitReached": { en: "This catalog has the maximum number of items.", he: "בקטלוג הזה יש את מספר הפריטים המרבי.", es: "Este catálogo tiene el número máximo de artículos.", fr: "Ce catalogue contient le nombre maximal d'articles.", ar: "يحتوي هذا الكتالوج على الحد الأقصى من العناصر.", ru: "В каталоге максимальное число позиций.", de: "Dieser Katalog hat die maximale Anzahl an Artikeln.", pt: "Este catálogo tem o número máximo de itens." },

  // Item sheet
  "catalog.newItem": { en: "New item", he: "פריט חדש", es: "Nuevo artículo", fr: "Nouvel article", ar: "عنصر جديد", ru: "Новая позиция", de: "Neuer Artikel", pt: "Novo item" },
  "catalog.editItem": { en: "Edit item", he: "עריכת פריט", es: "Editar artículo", fr: "Modifier l'article", ar: "تعديل العنصر", ru: "Изменить позицию", de: "Artikel bearbeiten", pt: "Editar item" },
  "catalog.type": { en: "Type", he: "סוג", es: "Tipo", fr: "Type", ar: "النوع", ru: "Тип", de: "Art", pt: "Tipo" },
  "catalog.type.product": { en: "Product", he: "מוצר", es: "Producto", fr: "Produit", ar: "منتج", ru: "Товар", de: "Produkt", pt: "Produto" },
  "catalog.type.service": { en: "Service", he: "שירות", es: "Servicio", fr: "Service", ar: "خدمة", ru: "Услуга", de: "Leistung", pt: "Serviço" },
  "catalog.name": { en: "Name", he: "שם", es: "Nombre", fr: "Nom", ar: "الاسم", ru: "Название", de: "Name", pt: "Nome" },
  "catalog.namePlaceholder": { en: "e.g. Margherita pizza", he: "למשל פיצה מרגריטה", es: "p. ej. Pizza margarita", fr: "ex. Pizza margherita", ar: "مثل بيتزا مارغريتا", ru: "например, пицца «Маргарита»", de: "z. B. Pizza Margherita", pt: "ex.: Pizza margherita" },
  "catalog.description": { en: "Description (optional)", he: "תיאור (לא חובה)", es: "Descripción (opcional)", fr: "Description (facultatif)", ar: "الوصف (اختياري)", ru: "Описание (необязательно)", de: "Beschreibung (optional)", pt: "Descrição (opcional)" },
  "catalog.price": { en: "Price", he: "מחיר", es: "Precio", fr: "Prix", ar: "السعر", ru: "Цена", de: "Preis", pt: "Preço" },
  "catalog.priceHelp": { en: "In {currency}. Use 0 for free.", he: "ב-{currency}. 0 = חינם.", es: "En {currency}. Pon 0 si es gratis.", fr: "En {currency}. 0 pour gratuit.", ar: "بعملة {currency}. استخدم 0 للمجاني.", ru: "В {currency}. 0 — бесплатно.", de: "In {currency}. 0 für kostenlos.", pt: "Em {currency}. Use 0 para grátis." },
  "catalog.currency": { en: "Currency", he: "מטבע", es: "Moneda", fr: "Devise", ar: "العملة", ru: "Валюта", de: "Währung", pt: "Moeda" },
  "catalog.currencyLocked": { en: "Every item in this catalog uses {currency}.", he: "כל הפריטים בקטלוג משתמשים ב-{currency}.", es: "Todos los artículos de este catálogo usan {currency}.", fr: "Tous les articles de ce catalogue sont en {currency}.", ar: "كل عناصر هذا الكتالوج بعملة {currency}.", ru: "Все позиции каталога в {currency}.", de: "Alle Artikel in diesem Katalog sind in {currency}.", pt: "Todos os itens deste catálogo usam {currency}." },
  "catalog.duration": { en: "Duration (minutes)", he: "משך (דקות)", es: "Duración (minutos)", fr: "Durée (minutes)", ar: "المدة (بالدقائق)", ru: "Длительность (мин)", de: "Dauer (Minuten)", pt: "Duração (minutos)" },
  "catalog.shorter": { en: "Shorter", he: "קצר יותר", es: "Más corto", fr: "Plus court", ar: "أقصر", ru: "Короче", de: "Kürzer", pt: "Mais curto" },
  "catalog.longer": { en: "Longer", he: "ארוך יותר", es: "Más largo", fr: "Plus long", ar: "أطول", ru: "Дольше", de: "Länger", pt: "Mais longo" },
  "catalog.trackStock": { en: "Limited stock", he: "מלאי מוגבל", es: "Stock limitado", fr: "Stock limité", ar: "مخزون محدود", ru: "Ограниченный запас", de: "Begrenzter Bestand", pt: "Estoque limitado" },
  "catalog.stock": { en: "Items in stock", he: "פריטים במלאי", es: "Unidades en stock", fr: "Quantité en stock", ar: "الكمية في المخزون", ru: "Количество в наличии", de: "Stück auf Lager", pt: "Unidades em estoque" },
  "catalog.stockHelp": { en: "Off means unlimited.", he: "כבוי = ללא הגבלה.", es: "Desactivado significa ilimitado.", fr: "Désactivé : illimité.", ar: "عند الإيقاف يكون غير محدود.", ru: "Выключено — без ограничений.", de: "Aus bedeutet unbegrenzt.", pt: "Desligado significa ilimitado." },
  "catalog.availableToggle": { en: "Available to customers", he: "זמין ללקוחות", es: "Disponible para clientes", fr: "Disponible pour les clients", ar: "متاح للعملاء", ru: "Доступно клиентам", de: "Für Kunden verfügbar", pt: "Disponível para clientes" },
  "catalog.photo": { en: "Photo", he: "תמונה", es: "Foto", fr: "Photo", ar: "الصورة", ru: "Фото", de: "Foto", pt: "Foto" },
  "catalog.addPhoto": { en: "Add photo", he: "הוספת תמונה", es: "Añadir foto", fr: "Ajouter une photo", ar: "إضافة صورة", ru: "Добавить фото", de: "Foto hinzufügen", pt: "Adicionar foto" },
  "catalog.changePhoto": { en: "Change photo", he: "החלפת תמונה", es: "Cambiar foto", fr: "Changer la photo", ar: "تغيير الصورة", ru: "Заменить фото", de: "Foto ändern", pt: "Trocar foto" },
  "catalog.removePhoto": { en: "Remove photo", he: "הסרת תמונה", es: "Quitar foto", fr: "Retirer la photo", ar: "إزالة الصورة", ru: "Удалить фото", de: "Foto entfernen", pt: "Remover foto" },
  "catalog.options": { en: "Options", he: "אפשרויות", es: "Opciones", fr: "Options", ar: "الخيارات", ru: "Варианты", de: "Optionen", pt: "Opções" },
  "catalog.optionsHelp": { en: "For example Size or Extras. A choice can add to the price.", he: "למשל גודל או תוספות. בחירה יכולה להוסיף למחיר.", es: "Por ejemplo Tamaño o Extras. Una opción puede sumar al precio.", fr: "Par exemple Taille ou Suppléments. Un choix peut s'ajouter au prix.", ar: "مثل الحجم أو الإضافات. قد يضيف الاختيار إلى السعر.", ru: "Например, размер или добавки. Вариант может увеличивать цену.", de: "Zum Beispiel Größe oder Extras. Eine Auswahl kann den Preis erhöhen.", pt: "Por exemplo Tamanho ou Extras. Uma escolha pode somar ao preço." },
  "catalog.addOption": { en: "Add option group", he: "הוספת קבוצת אפשרויות", es: "Añadir grupo de opciones", fr: "Ajouter un groupe d'options", ar: "إضافة مجموعة خيارات", ru: "Добавить группу вариантов", de: "Optionsgruppe hinzufügen", pt: "Adicionar grupo de opções" },
  "catalog.optionName": { en: "Option group", he: "קבוצת אפשרויות", es: "Grupo de opciones", fr: "Groupe d'options", ar: "مجموعة الخيارات", ru: "Группа вариантов", de: "Optionsgruppe", pt: "Grupo de opções" },
  "catalog.optionNamePlaceholder": { en: "e.g. Size", he: "למשל גודל", es: "p. ej. Tamaño", fr: "ex. Taille", ar: "مثل الحجم", ru: "например, размер", de: "z. B. Größe", pt: "ex.: Tamanho" },
  "catalog.optionRequired": { en: "Customer must choose", he: "הלקוח חייב לבחור", es: "El cliente debe elegir", fr: "Choix obligatoire", ar: "يجب على العميل الاختيار", ru: "Выбор обязателен", de: "Auswahl erforderlich", pt: "Cliente deve escolher" },
  "catalog.selection": { en: "How many choices", he: "כמה בחירות", es: "Cuántas opciones", fr: "Nombre de choix", ar: "عدد الاختيارات", ru: "Сколько вариантов", de: "Wie viele Auswahlen", pt: "Quantas escolhas" },
  "catalog.selection.single": { en: "One", he: "אחת", es: "Una", fr: "Un seul", ar: "واحد", ru: "Один", de: "Eine", pt: "Uma" },
  "catalog.selection.multi": { en: "Several", he: "כמה", es: "Varias", fr: "Plusieurs", ar: "عدة", ru: "Несколько", de: "Mehrere", pt: "Várias" },
  "catalog.choice": { en: "Choice", he: "בחירה", es: "Opción", fr: "Choix", ar: "الاختيار", ru: "Вариант", de: "Auswahl", pt: "Escolha" },
  "catalog.choicePrice": { en: "Extra", he: "תוספת", es: "Extra", fr: "Supplément", ar: "إضافي", ru: "Доплата", de: "Aufpreis", pt: "Extra" },
  "catalog.addChoice": { en: "Add choice", he: "הוספת בחירה", es: "Añadir opción", fr: "Ajouter un choix", ar: "إضافة اختيار", ru: "Добавить вариант", de: "Auswahl hinzufügen", pt: "Adicionar escolha" },
  "catalog.removeChoice": { en: "Remove choice", he: "הסרת בחירה", es: "Quitar opción", fr: "Retirer le choix", ar: "إزالة الاختيار", ru: "Удалить вариант", de: "Auswahl entfernen", pt: "Remover escolha" },
  "catalog.removeOption": { en: "Remove option group", he: "הסרת קבוצת אפשרויות", es: "Quitar grupo de opciones", fr: "Retirer le groupe d'options", ar: "إزالة مجموعة الخيارات", ru: "Удалить группу вариантов", de: "Optionsgruppe entfernen", pt: "Remover grupo de opções" },
  "catalog.delete": { en: "Delete item", he: "מחיקת פריט", es: "Eliminar artículo", fr: "Supprimer l'article", ar: "حذف العنصر", ru: "Удалить позицию", de: "Artikel löschen", pt: "Excluir item" },
  "catalog.deleteConfirm": { en: "Tap again to delete. Customers will no longer see it.", he: "הקישו שוב כדי למחוק. לקוחות לא יראו אותו יותר.", es: "Toca de nuevo para eliminar. Los clientes ya no lo verán.", fr: "Touchez à nouveau pour supprimer. Les clients ne le verront plus.", ar: "اضغط مرة أخرى للحذف. لن يراه العملاء بعد الآن.", ru: "Нажмите ещё раз, чтобы удалить. Клиенты больше не увидят позицию.", de: "Tippe erneut zum Löschen. Kunden sehen den Artikel dann nicht mehr.", pt: "Toque de novo para excluir. Os clientes não vão mais vê-lo." },

  // Validation (client side; the server checks the same rules)
  "catalog.error.name": { en: "Enter a name.", he: "הזינו שם.", es: "Escribe un nombre.", fr: "Saisissez un nom.", ar: "أدخل اسمًا.", ru: "Введите название.", de: "Gib einen Namen ein.", pt: "Digite um nome." },
  "catalog.error.priceEmpty": { en: "Enter a price.", he: "הזינו מחיר.", es: "Escribe un precio.", fr: "Saisissez un prix.", ar: "أدخل سعرًا.", ru: "Введите цену.", de: "Gib einen Preis ein.", pt: "Digite um preço." },
  "catalog.error.priceInvalid": { en: "Enter a number, like 12.50.", he: "הזינו מספר, למשל 12.50.", es: "Escribe un número, como 12.50.", fr: "Saisissez un nombre, par ex. 12,50.", ar: "أدخل رقمًا مثل 12.50.", ru: "Введите число, например 12.50.", de: "Gib eine Zahl ein, z. B. 12,50.", pt: "Digite um número, como 12,50." },
  "catalog.error.priceWhole": { en: "{currency} has no decimals. Enter a whole number.", he: "ל-{currency} אין ספרות עשרוניות. הזינו מספר שלם.", es: "{currency} no tiene decimales. Escribe un número entero.", fr: "{currency} n'a pas de décimales. Saisissez un nombre entier.", ar: "لا توجد كسور عشرية في {currency}. أدخل رقمًا صحيحًا.", ru: "У {currency} нет копеек. Введите целое число.", de: "{currency} hat keine Nachkommastellen. Gib eine ganze Zahl ein.", pt: "{currency} não tem decimais. Digite um número inteiro." },
  "catalog.error.priceDecimals": { en: "Use at most 2 decimals, without thousands separators.", he: "השתמשו בעד 2 ספרות אחרי הנקודה, בלי מפריד אלפים.", es: "Usa como máximo 2 decimales, sin separador de miles.", fr: "2 décimales au maximum, sans séparateur de milliers.", ar: "استخدم منزلتين عشريتين كحد أقصى، دون فاصل الآلاف.", ru: "Не больше 2 знаков после запятой, без разделителя тысяч.", de: "Höchstens 2 Nachkommastellen, ohne Tausendertrennzeichen.", pt: "Use no máximo 2 decimais, sem separador de milhar." },
  "catalog.error.priceTooLarge": { en: "That price is too high.", he: "המחיר גבוה מדי.", es: "Ese precio es demasiado alto.", fr: "Ce prix est trop élevé.", ar: "هذا السعر مرتفع جدًا.", ru: "Слишком высокая цена.", de: "Dieser Preis ist zu hoch.", pt: "Esse preço é alto demais." },
  "catalog.error.stock": { en: "Enter a whole number, 0 or more.", he: "הזינו מספר שלם, 0 ומעלה.", es: "Escribe un número entero, 0 o más.", fr: "Saisissez un nombre entier, 0 ou plus.", ar: "أدخل رقمًا صحيحًا، 0 أو أكثر.", ru: "Введите целое число от 0.", de: "Gib eine ganze Zahl ab 0 ein.", pt: "Digite um número inteiro, 0 ou mais." },
  "catalog.error.optionName": { en: "Name this option group.", he: "תנו שם לקבוצת האפשרויות.", es: "Ponle nombre al grupo de opciones.", fr: "Nommez ce groupe d'options.", ar: "أدخل اسمًا لمجموعة الخيارات.", ru: "Назовите группу вариантов.", de: "Benenne diese Optionsgruppe.", pt: "Dê um nome ao grupo de opções." },
  "catalog.error.choiceName": { en: "Name every choice.", he: "תנו שם לכל בחירה.", es: "Ponle nombre a cada opción.", fr: "Nommez chaque choix.", ar: "أدخل اسمًا لكل اختيار.", ru: "Назовите каждый вариант.", de: "Benenne jede Auswahl.", pt: "Dê um nome a cada escolha." },

  // Public business page
  "catalog.publicTitle": { en: "Products and services", he: "מוצרים ושירותים", es: "Productos y servicios", fr: "Produits et services", ar: "المنتجات والخدمات", ru: "Товары и услуги", de: "Produkte und Leistungen", pt: "Produtos e serviços" },
  "catalog.required": { en: "required", he: "חובה", es: "obligatorio", fr: "obligatoire", ar: "إلزامي", ru: "обязательно", de: "erforderlich", pt: "obrigatório" },
} satisfies Record<string, Translations>;

export type CatalogStringKey = keyof typeof STRINGS;

/** The word for `key` in `language`, English when missing; null when `key` is not one of these. */
export function catalogString(language: string, key: string): string | null {
  const entry = (STRINGS as Record<string, Translations>)[key];
  if (!entry) {
    return null;
  }
  return entry[language as AppLanguageCode] ?? entry.en;
}
