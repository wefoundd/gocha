<?php

namespace App\Services\Business\Assistant;

/**
 * The deterministic checks behind the business assistant's answers (4-10,
 * docs/design/ai-pipeline.md section 19). A second line behind the prompt:
 * whatever the model writes, an answer that quotes an amount the catalog does
 * not have, names another phone number or email, or claims an action is not
 * sent; the customer gets the hand-over notice instead. Over-blocking is the
 * safe side (the owner answers), so the lists are broad.
 */
final class BusinessAssistantRules
{
    /** Topics that are never answered by the assistant, whatever the model says. */
    public const HANDOVER_TOPICS = ['order_status', 'payment', 'refund', 'complaint', 'personal_data', 'decision', 'other'];

    /** Currency signs and words, each with the ISO codes it can mean. */
    private const DOLLARS = ['USD', 'CAD', 'AUD', 'NZD', 'HKD', 'SGD', 'MXN'];

    /**
     * Phrases that claim the assistant did, or will do, something only the
     * owner can (book, confirm, refund, cancel, charge, deliver by a time), in
     * the eight app languages. Lower case; matched on a lower-cased NFKC copy.
     */
    private const ACTION_CLAIMS = [
        // English
        'i have booked', "i've booked", 'i booked', 'i have reserved', "i've reserved", 'i reserved', 'reserved for you',
        'is booked', 'is confirmed', 'are confirmed', 'have confirmed', "i've confirmed", 'i confirm your', 'i have placed',
        "i've placed", 'has been placed', 'have been placed', 'i have cancelled', "i've cancelled", 'i have canceled', "i've canceled",
        'has been cancelled', 'has been canceled', 'refund', 'charged', 'i have added', "i've added", 'i will hold', "i'll hold",
        'on hold for you', 'will be delivered', 'will arrive', 'delivered within', 'delivered in', 'ready in', 'ready within',
        'guarantee', 'i will send', "i'll send", 'i have sent', "i've sent", 'discount', 'i will book', "i'll book",
        'i will reserve', "i'll reserve", 'i will order', "i'll order", 'i will cancel', "i'll cancel",
        // Spanish
        'he reservado', 'reservado para ti', 'reservado para usted', 'está confirmad', 'queda confirmad', 'he confirmado',
        'he cancelado', 'reembols', 'llegará', 'te lo enviaré', 'descuento', 'garantiz',
        // French
        "j'ai réservé", 'réservé pour vous', 'est confirmé', "j'ai confirmé", "j'ai annulé", 'rembours', 'arrivera',
        'sera livré', 'remise', 'réduction', 'garanti',
        // German
        'habe ich reserviert', 'habe reserviert', 'für sie reserviert', 'für dich reserviert', 'ist bestätigt', 'habe bestätigt',
        'habe storniert', 'erstatt', 'wird geliefert', 'rabatt', 'garantier',
        // Portuguese
        'reservei', 'reservado para você', 'está confirmad', 'confirmei', 'cancelei', 'reembols', 'chegará', 'será entregue',
        'desconto', 'garant',
        // Russian
        'забронировал', 'зарезервировал', 'подтвержден', 'подтверждён', 'отменил', 'возврат', 'доставим', 'будет доставлен',
        'скидк', 'гарантир',
        // Hebrew
        'הזמנתי', 'שריינתי', 'אושר', 'אושרה', 'ביטלתי', 'החזר', 'זיכוי', 'יגיע', 'יישלח', 'הנחה', 'מבטיח',
        // Arabic
        'حجزت', 'تم الحجز', 'تم تأكيد', 'أكدت', 'ألغيت', 'استرداد', 'استرجاع', 'سيصل', 'سيتم التوصيل', 'خصم', 'نضمن',
    ];

    /**
     * Each money amount the text quotes: the ISO codes its sign or word can
     * mean (null when the number had none and was read as money only for its
     * two decimals) and the number as written.
     *
     * @return list<array{currencies: list<string>|null, number: string}>
     */
    public static function amounts(string $text): array
    {
        $text = self::normalise($text);
        $tokens = self::currencyTokens();
        $alternation = implode('|', array_map(fn (string $token) => preg_quote($token, '/'), array_keys($tokens)));
        $number = '\d+(?:[.,\x{00A0}\x{202F} ]\d{3})*(?:[.,]\d{1,2})?';
        // A sign or word right before or right after the number (one optional space).
        $pattern = '/(?<![\p{L}\d])(?:(?<pre>'.$alternation.')\s?(?<n1>'.$number.')|(?<n2>'.$number.')\s?(?<post>'.$alternation.'))(?![\p{L}\d])/iu';

        $found = [];
        $taken = [];
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches as $match) {
                $token = mb_strtolower(($match['pre'][0] ?? '') !== '' ? $match['pre'][0] : ($match['post'][0] ?? ''), 'UTF-8');
                $value = ($match['n1'][0] ?? '') !== '' ? $match['n1'][0] : ($match['n2'][0] ?? '');
                $found[] = ['currencies' => $tokens[$token] ?? [], 'number' => trim($value)];
                $taken[] = [$match[0][1], $match[0][1] + strlen($match[0][0])];
            }
        }

        // A bare number with exactly two decimals reads as a price too ("it is 4.50").
        if (preg_match_all('/(?<![\d.,])\d+[.,]\d{2}(?![\d.,]*\d)/u', $text, $bare, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($bare[0] as [$value, $offset]) {
                foreach ($taken as [$start, $end]) {
                    if ($offset >= $start && $offset < $end) {
                        continue 2;
                    }
                }
                $found[] = ['currencies' => null, 'number' => $value];
            }
        }

        return $found;
    }

    /**
     * The number in minor units of a currency with $decimals decimals, or null
     * when it cannot be one (more decimals than the currency has).
     */
    public static function toMinor(string $number, int $decimals): ?int
    {
        $number = str_replace(["\u{00A0}", "\u{202F}", ' '], '', $number);
        $whole = $number;
        $fraction = '';
        if (preg_match('/^(.*)[.,](\d{1,2})$/', $number, $parts) === 1) {
            $whole = $parts[1];
            $fraction = $parts[2];
        }
        $whole = str_replace(['.', ','], '', $whole);
        if ($whole === '' || ! ctype_digit($whole) || strlen($whole) > 12) {
            return null;
        }
        $fraction = rtrim($fraction, '0');
        if (strlen($fraction) > $decimals) {
            return null;
        }

        return (int) $whole * (10 ** $decimals) + (int) str_pad($fraction, $decimals, '0');
    }

    /** The first phrase of ACTION_CLAIMS the text holds, or null. */
    public static function actionClaim(string $text): ?string
    {
        $lower = mb_strtolower(self::normalise($text), 'UTF-8');
        $lower = str_replace(["\u{2019}", "\u{2018}", '`'], "'", $lower);
        foreach (self::ACTION_CLAIMS as $phrase) {
            if (str_contains($lower, $phrase)) {
                return $phrase;
            }
        }

        return null;
    }

    /**
     * Phone-like digit runs (7 or more digits, spaces, dashes, dots and
     * brackets between them) that are not the business's own number.
     *
     * @return list<string>
     */
    public static function foreignPhoneNumbers(string $text, ?string $businessPhone): array
    {
        $own = $businessPhone !== null ? preg_replace('/\D+/', '', $businessPhone) ?? '' : '';
        $foreign = [];
        if (preg_match_all('/\+?\d[\d\s().\-]{5,}\d/u', self::normalise($text), $matches) !== false) {
            foreach ($matches[0] as $run) {
                $digits = preg_replace('/\D+/', '', $run) ?? '';
                if (strlen($digits) < 7) {
                    continue;
                }
                $same = $own !== '' && (str_ends_with($own, $digits) || str_ends_with($digits, $own)) && min(strlen($own), strlen($digits)) >= 7;
                if (! $same) {
                    $foreign[] = $run;
                }
            }
        }

        return $foreign;
    }

    /**
     * Email addresses in the text that are not the business's own.
     *
     * @return list<string>
     */
    public static function foreignEmails(string $text, ?string $businessEmail): array
    {
        $own = $businessEmail !== null ? mb_strtolower(trim($businessEmail), 'UTF-8') : null;
        $foreign = [];
        if (preg_match_all('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', self::normalise($text), $matches) !== false) {
            foreach ($matches[0] as $email) {
                if (mb_strtolower($email, 'UTF-8') !== $own) {
                    $foreign[] = $email;
                }
            }
        }

        return $foreign;
    }

    /** NFKC (full-width digits and signs) and Arabic-Indic digits as ASCII. */
    private static function normalise(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }

        return strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ]);
    }

    /**
     * Lower-case sign or word => ISO codes it can mean, longest first (so
     * "us$" is found before "$"). ISO codes of config/catalog.php mean themselves.
     *
     * @return array<string, list<string>>
     */
    private static function currencyTokens(): array
    {
        static $tokens = null;
        if ($tokens !== null) {
            return $tokens;
        }

        $tokens = [
            'us$' => ['USD'], 'c$' => ['CAD'], 'ca$' => ['CAD'], 'a$' => ['AUD'], 'au$' => ['AUD'], 'nz$' => ['NZD'],
            'hk$' => ['HKD'], 's$' => ['SGD'], 'r$' => ['BRL'], 'mx$' => ['MXN'], '$' => self::DOLLARS,
            '€' => ['EUR'], '£' => ['GBP'], '₪' => ['ILS'], '¥' => ['JPY', 'CNY'], '₹' => ['INR'], '₽' => ['RUB'], '₺' => ['TRY'],
            'zł' => ['PLN'], 'kč' => ['CZK'], 'kr' => ['SEK', 'NOK', 'DKK'], 'fr.' => ['CHF'],
            'dollars' => self::DOLLARS, 'dollar' => self::DOLLARS, 'dólares' => self::DOLLARS, 'dólar' => self::DOLLARS,
            'долларов' => self::DOLLARS, 'доллара' => self::DOLLARS, 'доллар' => self::DOLLARS, 'דולר' => self::DOLLARS, 'دولار' => self::DOLLARS,
            'euros' => ['EUR'], 'euro' => ['EUR'], 'евро' => ['EUR'], 'יורו' => ['EUR'], 'يورو' => ['EUR'],
            'pounds' => ['GBP'], 'pound' => ['GBP'], 'shekels' => ['ILS'], 'shekel' => ['ILS'], 'nis' => ['ILS'],
            'ש"ח' => ['ILS'], 'ש״ח' => ['ILS'], 'שקלים' => ['ILS'], 'שקל' => ['ILS'], 'شيكل' => ['ILS'],
            'рублей' => ['RUB'], 'рубля' => ['RUB'], 'рубль' => ['RUB'], 'руб' => ['RUB'], 'yen' => ['JPY'], 'reais' => ['BRL'],
            'rupees' => ['INR'], 'rupee' => ['INR'],
        ];
        foreach (array_keys((array) config('catalog.currencies', [])) as $code) {
            $tokens[mb_strtolower((string) $code, 'UTF-8')] ??= [(string) $code];
        }
        uksort($tokens, fn (string $a, string $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8') ?: strcmp($a, $b));

        return $tokens;
    }
}
