<?php

namespace App\Services\GochaAi;

use App\Services\Ai\Pipeline\AiConsent;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiBudgetExceededException;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\Output\OutputValidator;
use App\Services\Ai\Output\TextRules;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use Illuminate\Support\Str;
use RuntimeException;

class GochaAiChatService
{
    public function __construct(
        private readonly MeteredOpenAiClient $openAi,
        private readonly AiConsent $consent,
    ) {
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     */
    public function reply(User $user, string $message, array $history = []): string
    {
        // The controller answers 403 first; this is the guard no caller can skip.
        if (! $this->consent->canTrigger($user, AiConsent::ASSISTANT_CHAT)) {
            throw new RuntimeException('Turn on AI features in Settings to chat with Gocha AI.');
        }

        $trimmed = trim($message);
        if ($trimmed === '') {
            throw new RuntimeException('Message is empty.');
        }

        // 4-04, docs/design/ai-prompt-safety.md: the system prompt is fixed. The person's
        // name is data, earlier turns are cleaned and capped, and only their own
        // message is the request.
        $turnChars = (int) config('gocha.ai.prompt.chat_turn_chars', 4000);
        $name = trim($user->chatDisplayName() ?: $user->name ?: '');
        $builder = PromptBuilder::for(new PromptSpec('gocha-ai-chat', $this->systemPrompt()))
            ->history($history, $turnChars, (int) config('gocha.gocha_ai.max_history', 20))
            ->request($trimmed, $turnChars);
        if ($name !== '') {
            $builder->dataJson('user_profile', 'the profile of the user you are talking to', ['displayName' => $name], 80);
        }
        $messages = $builder->build()->messages;

        $correlationId = 'gocha-ai-'.Str::uuid()->toString();

        try {
            $reply = $this->openAi->chatText(
                $messages,
                $correlationId,
                'gocha-ai-chat',
                (int) config('gocha.gocha_ai.max_tokens', 600),
            );
        } catch (OpenAiCircuitOpenException|OpenAiBudgetExceededException $e) {
            return 'I am busy right now. Please try again in a few minutes.';
        }

        return $this->sanitizeReply($reply);
    }

    private function systemPrompt(): string
    {
        $rules = config('gocha.ai.style_rules', []);
        $ruleText = is_array($rules) && $rules !== []
            ? implode(' ', array_map(fn ($rule) => (string) $rule, $rules))
            : '';

        return 'You are Gocha AI, the built-in assistant in the Gocha messaging app. '
            .'You help the user with everyday questions, planning, writing, local recommendations, and getting things done. '
            .'Their display name is in the user profile data; you may address them by it. '
            .'Be concise, friendly, and practical. Use short paragraphs. '
            .'If you are unsure, say so. Do not invent live prices, inventory, or booking confirmations. '
            .$ruleText;
    }

    /**
     * The shared output rules (4-04): hidden characters out, forbidden
     * characters replaced, a length cap. Links and angle brackets are allowed
     * here on purpose: the prompt holds only this person's own words, and they
     * may ask for a link or for code. 4-08 tightens this when search results
     * from other people's messages enter the prompt.
     */
    private function sanitizeReply(string $reply): string
    {
        $text = (new OutputValidator())->text($reply, new TextRules(
            maxChars: (int) config('gocha.ai.prompt.chat_reply_chars', 8000),
            cutWhenTooLong: true,
            forbidden: TextRules::NEUTRALISE,
            forbiddenReplacement: ',',
            urls: TextRules::ALLOW,
            html: TextRules::ALLOW,
        ));

        return $text !== '' ? $text : 'Sorry, I could not form a reply. Please try again.';
    }
}
