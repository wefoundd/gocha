<?php

namespace App\Services\Business\Assistant;

/**
 * Fixed words the business assistant sends without a model call (4-10): the
 * hand-over notice, in the customer's app language (users.language), English
 * otherwise. Written by us, so no output check is needed.
 */
final class BusinessAssistantCopy
{
    private const HANDOVER = [
        'en' => 'Thanks for your message. I have passed it to the team, and they will reply here as soon as they can.',
        'he' => 'תודה על ההודעה. העברתי אותה לצוות, והם יענו כאן בהקדם האפשרי.',
        'ar' => 'شكرًا على رسالتك. لقد أحلتها إلى الفريق، وسيردّون هنا في أقرب وقت ممكن.',
        'es' => 'Gracias por tu mensaje. Se lo he pasado al equipo y te responderán aquí lo antes posible.',
        'fr' => 'Merci pour votre message. Je l\'ai transmis à l\'équipe, qui vous répondra ici dès que possible.',
        'ru' => 'Спасибо за сообщение. Я передал его команде, и вам ответят здесь, как только смогут.',
        'de' => 'Danke für deine Nachricht. Ich habe sie an das Team weitergegeben, es antwortet dir hier so bald wie möglich.',
        'pt' => 'Obrigado pela sua mensagem. Eu a encaminhei para a equipe, que vai responder aqui assim que puder.',
    ];

    /** The line the owner's push carries for a hand-over (server previews stay English). */
    public const OWNER_PUSH = 'A customer is waiting for your reply (the automated assistant handed over).';

    public static function handover(?string $language): string
    {
        return self::HANDOVER[(string) $language] ?? self::HANDOVER['en'];
    }

    /** @return list<string> */
    public static function languages(): array
    {
        return array_keys(self::HANDOVER);
    }
}
