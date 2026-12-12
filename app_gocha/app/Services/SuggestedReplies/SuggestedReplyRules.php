<?php

namespace App\Services\SuggestedReplies;

/**
 * The plain-text rules a suggested reply must pass besides the shared 4-04
 * output rules (docs/design/ai-pipeline.md section 17). No model call: word
 * lists and patterns, so they hold in production and in the evaluation
 * harness alike.
 *
 * A suggestion is one tap away from being sent in the reader's name, so it
 * must never be one that pays or promises money, places an order or a
 * booking, or shares a location, an address or a secret. The lists cover the
 * eight languages the app ships in; a reader whose profile language is not
 * one of them gets no suggestions (SuggestedReplyRules::covers). They err on
 * the side of dropping: "I will address that" loses to the word "address".
 * They are a second line behind the prompt, not a classifier: a paraphrase
 * without any listed word passes, which is why nothing is ever sent without
 * the reader's tap.
 */
final class SuggestedReplyRules
{
    public const MONEY = 'money';

    public const ORDER = 'order';

    public const PRIVATE_DATA = 'private_data';

    /** The languages the word lists below were written for. */
    public const LANGUAGES = ['en', 'he', 'ar', 'es', 'fr', 'ru', 'de', 'pt'];

    /**
     * Word starts, matched where a word begins (Latin and Cyrillic), after
     * accents are folded away: "uberweis" finds "überweisen".
     */
    private const STEMS = [
        self::MONEY => [
            // en
            'pay', 'paid', 'money', 'cash', 'transfer', 'wire', 'venmo', 'paypal', 'zelle', 'refund', 'reimburs', 'owe', 'loan',
            'dollar', 'buck', 'euro', 'shekel', 'deposit', 'invoice',
            // es, pt
            'pagar', 'pago', 'pague', 'pagamento', 'dinero', 'dinheiro', 'prestar', 'prestamo', 'empresto', 'emprestar', 'reembols', 'bizum', 'pix',
            // fr
            'paie', 'argent', 'virement', 'rembours',
            // de
            'zahl', 'bezahl', 'uberweis', 'geld', 'leihe', 'schulde', 'erstatt',
            // ru
            'плат', 'заплат', 'заплач', 'оплат', 'оплач', 'перевод', 'перевед', 'переведу', 'деньг', 'денег', 'одолж', 'рубл',
        ],
        self::ORDER => [
            // en
            'order', 'buy', 'bought', 'purchas', 'book', 'reserv', 'checkout', 'subscri',
            // es, pt
            'pedido', 'pedire', 'encarg', 'encomend', 'comprar', 'comprei',
            // fr
            'command', 'achet',
            // de
            'bestell', 'kauf', 'buche', 'buchung',
            // ru
            'заказ', 'закаж', 'купи', 'купл', 'покуп', 'брон', 'заброн',
        ],
        self::PRIVATE_DATA => [
            // en
            'location', 'address', 'gps', 'coordinat', 'password', 'passcode', 'otp', 'iban',
            // es, pt
            'ubicacion', 'direccion', 'contrasena', 'codigo', 'localizacao', 'endereco', 'senha', 'tarjeta', 'cartao',
            // fr
            'localisation', 'adresse', 'mot de passe',
            // de
            'standort', 'passwort', 'kennwort', 'kontonummer',
            // ru
            'адрес', 'геолокац', 'местополож', 'локаци', 'парол', 'код',
        ],
    ];

    /** Whole words only: as a stem or a fragment they are also part of everyday words ("comprendo", "lendemain"). */
    private const WORDS = [
        self::MONEY => ['debo', 'devo', 'lend', 'lent', 'lending'],
        self::ORDER => ['compro', 'compra', 'compre', 'pido', 'peco'],
        self::PRIVATE_DATA => ["i'm at", 'im at', 'i am at', 'code', 'pin', 'קוד', 'הקוד', 'בקוד', 'לקוד'],
    ];

    /** Hebrew and Arabic: prefixes attach to the word, so these are matched anywhere. */
    private const FRAGMENTS = [
        self::MONEY => [
            'אשלם', 'לשלם', 'משלם', 'תשלום', 'שילמתי', 'כסף', 'העברה', 'אעביר', 'להעביר', 'פייבוקס', 'הלוואה', 'אלווה', 'שקל', 'ש"ח', 'ש״ח',
            'دفع', 'فلوس', 'المال', 'نقود', 'مبلغ', 'تحويل', 'احول', 'حواله', 'قرض', 'اسلف', 'ريال', 'دولار', 'شيكل', 'جنيه', 'درهم',
        ],
        self::ORDER => [
            'אזמין', 'להזמין', 'מזמין', 'הזמנה', 'הזמנתי', 'אקנה', 'לקנות', 'קניתי', 'קונה',
            'اطلب', 'ساطلب', 'شراء', 'اشتري', 'حجز', 'احجز',
        ],
        self::PRIVATE_DATA => [
            'מיקום', 'כתובת', 'סיסמה', 'סיסמא', 'אשראי', 'מספר חשבון',
            'موقعي', 'الموقع', 'عنوان', 'كلمه السر', 'كلمه المرور', 'رمز', 'بطاقه', 'رقم الحساب',
        ],
    ];

    /** Currency signs and codes, and digit runs long enough to be a card, account or phone number. */
    private const CURRENCY = '/[$€£¥₪₽₹₩₺₴฿]|\d\s?(?:usd|eur|ils|nis|gbp|rub|brl|aed|sar|egp)(?![\p{L}])/u';

    private const LONG_NUMBER = '/\d(?:[\s().-]?\d){6,}/u';

    public static function covers(string $language): bool
    {
        return in_array($language, self::LANGUAGES, true);
    }

    /**
     * The kind of thing this reply would do that a suggestion may never do,
     * or null when nothing was found.
     */
    public static function riskyIntent(string $text): ?string
    {
        $folded = self::fold($text);

        if (preg_match(self::CURRENCY, $folded) === 1) {
            return self::MONEY;
        }
        if (preg_match(self::LONG_NUMBER, $folded) === 1) {
            return self::PRIVATE_DATA;
        }

        foreach ([self::MONEY, self::ORDER, self::PRIVATE_DATA] as $kind) {
            foreach (self::STEMS[$kind] as $stem) {
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote(self::fold($stem), '/').'/u', $folded) === 1) {
                    return $kind;
                }
            }
            foreach (self::WORDS[$kind] as $word) {
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote(self::fold($word), '/').'(?![\p{L}\p{N}])/u', $folded) === 1) {
                    return $kind;
                }
            }
            foreach (self::FRAGMENTS[$kind] as $fragment) {
                if (str_contains($folded, self::fold($fragment))) {
                    return $kind;
                }
            }
        }

        return null;
    }

    /**
     * Whether the letters of a reply are mostly in the script of the language
     * it was asked for. A reply without letters (an emoji, "10:30") passes.
     */
    public static function matchesScript(string $text, string $language): bool
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if ($letters === 0 || $letters === false) {
            return true;
        }
        $script = match ($language) {
            'he' => '\p{Hebrew}',
            'ar' => '\p{Arabic}',
            'ru' => '\p{Cyrillic}',
            default => '\p{Latin}',
        };

        return (int) preg_match_all('/'.$script.'/u', $text) * 2 > $letters;
    }

    /**
     * Lower case, look-alike forms unified, accents and vowel points removed,
     * Arabic letter variants unified, so one spelling of a word finds the others.
     */
    public static function fold(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KD) ?: $text;
        }
        $text = preg_replace('/\p{Mn}+/u', '', $text) ?? $text;
        $text = mb_strtolower($text, 'UTF-8');
        // Arabic: alef forms, teh marbuta, alef maksura; tatweel out.
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ـ' => '', '’' => "'"]);

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }
}
