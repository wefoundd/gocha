# What's new: Phase 3 (Gocha Business) draft

Draft for App Store Connect "What's New in This Version" and Play Console "Release
notes", for the first store build from `phase/3`. Short on purpose (Play allows 500
characters per language; every block below is well under that).

Rules for this text:

- It lists only what is built **and switched on** in that build. Payments are off and
  the native apps have no payment sheet, so there is **no payment line**. Do not add one
  until the native sheet ships and payments are switched on.
- Add the optional AI line only if `GOCHA_BUSINESS_EXTRACTION_ENABLED` is on in
  production when the build goes live.
- If Phase 1A, 1B or 2 ship in the same build, their changes need lines too (none are
  drafted here; calls stay out while `GOCHA_CALLS_ENABLED` is false).
- The translations are drafts. **Owner:** have a native speaker check each one before
  submission. When pasting into `apple-app-store/metadata/en-US/release_notes.txt`
  (the version bump step), replace the 1.0 text there.

Suggested store locales: App Store `en-US`, `he`, `es-ES` (or `es-MX`), `fr-FR`,
`ar-SA`, `ru`, `de-DE`, `pt-BR`; Play `en-US`, `iw-IL`, `es-ES` (or `es-419`), `fr-FR`,
`ar`, `ru-RU`, `de-DE`, `pt-BR`. Only `en-US` listing text exists in this repo; the other
store languages must be added in the consoles first.

## English (en)

```
New in Gocha:
• Discover businesses: search, categories, photos and catalogs
• Message a business from its page
• Book a service from a business's page or chat, and follow it on one card
• Business owners: list your business, add photos and a catalog, get verified, and manage bookings and orders
• Fixes and improvements
```

Optional AI line: `• Business owners: set up your listing with AI from your website or a menu photo, then review it`

## Hebrew (he)

```
חדש ב-Gocha:
• גלו עסקים: חיפוש, קטגוריות, תמונות וקטלוגים
• שלחו הודעה לעסק ישירות מהעמוד שלו
• קבעו תור לשירות מעמוד העסק או מהצ'אט, ועקבו אחריו בכרטיס אחד
• בעלי עסקים: פרסמו את העסק, הוסיפו תמונות וקטלוג, עברו אימות ונהלו תורים והזמנות
• תיקונים ושיפורים
```

Optional AI line: `• בעלי עסקים: הגדירו את דף העסק בעזרת AI מהאתר או מתמונת תפריט, ובדקו אותו לפני הפרסום`

## Spanish (es)

```
Novedades en Gocha:
• Descubre negocios: búsqueda, categorías, fotos y catálogos
• Escribe a un negocio desde su página
• Reserva un servicio desde la página o el chat del negocio y síguelo en una sola tarjeta
• Para negocios: publica tu negocio, añade fotos y un catálogo, verifícalo y gestiona reservas y pedidos
• Correcciones y mejoras
```

Optional AI line: `• Para negocios: crea tu ficha con IA a partir de tu web o de una foto del menú y revísala antes de publicarla`

## French (fr)

```
Nouveautés de Gocha :
• Découvrez des commerces : recherche, catégories, photos et catalogues
• Écrivez à un commerce depuis sa page
• Réservez un service depuis la page ou le chat du commerce et suivez-le sur une seule carte
• Pour les professionnels : publiez votre commerce, ajoutez des photos et un catalogue, faites-le vérifier et gérez réservations et commandes
• Corrections et améliorations
```

Optional AI line: `• Pour les professionnels : créez votre fiche avec l'IA à partir de votre site ou d'une photo du menu, puis vérifiez-la`

## Arabic (ar)

```
الجديد في Gocha:
• اكتشف الأنشطة التجارية: بحث وفئات وصور وكتالوجات
• راسل النشاط التجاري مباشرةً من صفحته
• احجز خدمة من صفحة النشاط التجاري أو من المحادثة وتابعها في بطاقة واحدة
• لأصحاب الأنشطة التجارية: أضف نشاطك وصوره وكتالوجه، ووثّقه، وأدِر الحجوزات والطلبات
• إصلاحات وتحسينات
```

Optional AI line: `• لأصحاب الأنشطة التجارية: أنشئ صفحة نشاطك بالذكاء الاصطناعي من موقعك أو من صورة القائمة، ثم راجعها`

## Russian (ru)

```
Новое в Gocha:
• Компании рядом: поиск, категории, фото и каталоги
• Пишите компании прямо с её страницы
• Записывайтесь на услугу со страницы компании или из чата и следите за записью в одной карточке
• Для владельцев бизнеса: разместите компанию, добавьте фото и каталог, пройдите проверку и управляйте записями и заказами
• Исправления и улучшения
```

Optional AI line: `• Для владельцев бизнеса: заполните страницу компании с помощью ИИ по сайту или фото меню, а затем проверьте её`

## German (de)

```
Neu in Gocha:
• Unternehmen entdecken: Suche, Kategorien, Fotos und Kataloge
• Unternehmen direkt über ihre Seite anschreiben
• Termine über die Unternehmensseite oder den Chat buchen und auf einer Karte verfolgen
• Für Unternehmen: Unternehmen eintragen, Fotos und Katalog hinzufügen, verifizieren lassen und Buchungen und Bestellungen verwalten
• Fehlerbehebungen und Verbesserungen
```

Optional AI line: `• Für Unternehmen: Eintrag mit KI aus der Website oder einem Foto der Speisekarte erstellen und vor dem Veröffentlichen prüfen`

## Portuguese (pt)

```
Novidades no Gocha:
• Descubra empresas: busca, categorias, fotos e catálogos
• Envie mensagem a uma empresa direto da página dela
• Agende um serviço pela página ou pelo chat da empresa e acompanhe tudo em um só cartão
• Para empresas: cadastre seu negócio, adicione fotos e catálogo, faça a verificação e gerencie agendamentos e pedidos
• Correções e melhorias
```

Optional AI line: `• Para empresas: crie seu perfil com IA a partir do site ou de uma foto do cardápio e revise antes de publicar`
