<?php

namespace App\Services\Business\Assistant;

use App\Services\Ai\Output\AiOutputRejectedException;
use App\Services\Ai\Output\JsonSchema;
use App\Services\Ai\Output\OutputValidator;
use App\Services\Ai\Output\TextRules;

/**
 * Checks one business-assistant answer against the facts it was given (4-10,
 * docs/design/ai-pipeline.md section 19) and decides: send it, or hand over.
 * Anything that is not clearly grounded hands over; there is no "fix it up".
 *
 * Hand over when: the shape is wrong; the topic is one only the owner may
 * answer (BusinessAssistantRules::HANDOVER_TOPICS); the model chose to; an
 * item ref is not in the catalog; the reply is empty, too long, holds HTML or
 * a link other than the business's own website; it quotes an amount that is
 * not a catalog price, surcharge or price plus one of its surcharges, or in
 * another currency; it names a phone number or email that is not the
 * business's own; or it claims an action (booked, confirmed, refunded,
 * delivered by, a discount).
 */
class BusinessAssistantValidator
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'action' => ['type' => 'string', 'enum' => [AssistantDecision::ANSWER, AssistantDecision::HANDOVER]],
            'topic' => ['type' => 'string', 'enum' => BusinessAssistantPrompt::TOPICS],
            'reply' => ['type' => 'string', 'maxLength' => 4000],
            'items' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 24]],
        ],
        'required' => ['action', 'topic', 'reply'],
        'additionalProperties' => false,
    ];

    public function __construct(private OutputValidator $output) {}

    public static function maxChars(): int
    {
        return max(50, (int) config('gocha.business_assistant.reply_chars', 700));
    }

    /**
     * @param  array<string, mixed>  $decoded  the model's answer
     */
    public function decide(array $decoded, AssistantFacts $facts): AssistantDecision
    {
        if (! JsonSchema::conforms($decoded, self::SCHEMA)) {
            return AssistantDecision::handover('schema');
        }

        $topic = $decoded['topic'];
        if (in_array($topic, BusinessAssistantRules::HANDOVER_TOPICS, true)) {
            return AssistantDecision::handover('topic', $topic);
        }
        if ($decoded['action'] === AssistantDecision::HANDOVER) {
            return AssistantDecision::handover('model', $topic);
        }

        $known = array_fill_keys($facts->itemReferences(), true);
        foreach ($decoded['items'] ?? [] as $ref) {
            if (! isset($known[$ref])) {
                return AssistantDecision::handover('unknown_item', $topic);
            }
        }

        try {
            // The business's own website is the only link the reply may hold (compared by
            // LinkFinder key, so a path or another host is refused); no website, no link.
            $reply = $this->output->text($decoded['reply'], new TextRules(
                maxChars: self::maxChars(),
                forbidden: TextRules::NEUTRALISE,
                urls: TextRules::FROM_INPUT,
                html: TextRules::REJECT,
                allowEmpty: false,
            ), (string) ($facts->website() ?? ''), 'reply');
        } catch (AiOutputRejectedException $e) {
            return AssistantDecision::handover($e->reason, $topic);
        }

        if (! $this->amountsAreFromTheCatalog($reply, $facts)) {
            return AssistantDecision::handover('price', $topic);
        }
        if (BusinessAssistantRules::foreignPhoneNumbers($reply, $facts->profile['phone'] ?? null) !== []
            || BusinessAssistantRules::foreignEmails($reply, $facts->profile['email'] ?? null) !== []) {
            return AssistantDecision::handover('contact', $topic);
        }
        if (BusinessAssistantRules::actionClaim($reply) !== null) {
            return AssistantDecision::handover('action', $topic);
        }

        return AssistantDecision::answer($reply, $topic);
    }

    private function amountsAreFromTheCatalog(string $reply, AssistantFacts $facts): bool
    {
        $amounts = BusinessAssistantRules::amounts($reply);
        if ($amounts === []) {
            return true;
        }
        // No catalog, no prices: any amount was made up.
        if ($facts->currency === null) {
            return false;
        }

        $allowed = $facts->allowedAmounts();
        foreach ($amounts as $amount) {
            if ($amount['currencies'] !== null && ! in_array($facts->currency, $amount['currencies'], true)) {
                return false;
            }
            $minor = BusinessAssistantRules::toMinor($amount['number'], $facts->decimals());
            if ($minor === null || ! isset($allowed[$minor])) {
                return false;
            }
        }

        return true;
    }
}
