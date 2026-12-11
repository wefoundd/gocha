<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\Http;

/** Helpers for the AI pipeline tests (4-01). OpenAI is always faked. */
trait InteractsWithAiPipeline
{
    protected function enableAiPipeline(array $overrides = []): void
    {
        config(['gocha.ai_pipeline.enabled' => true]);
        foreach ($overrides as $key => $value) {
            config(['gocha.ai_pipeline.'.$key => $value]);
        }
    }

    /** A valid Catch Up answer with a token count, as OpenAI would send it. */
    protected function fakeOpenAiBrief(int $promptTokens = 1000, int $completionTokens = 100): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode([
                        'summary' => 'A short recap.',
                        'attention' => [],
                        'plans' => [],
                        'priority' => 'low',
                    ])],
                ]],
                'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens],
            ], 200),
        ]);
    }

    protected function startAiConversation(User $a, User $b): int
    {
        return (int) $this->actingAs($a)->postJson('/api/conversations', [
            'participantUserId' => $b->id,
        ])->json('conversation.id');
    }

    protected function sendAiText(User $from, int $conversationId, string $text = 'Hello there'): void
    {
        $this->actingAs($from)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => $text,
        ])->assertCreated();
    }
}
