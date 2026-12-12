<?php

namespace Tests\Support;

use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;

/**
 * A prompt for tests that call MeteredOpenAiClient directly. Its chat methods
 * take only a BuiltPrompt, which only PromptBuilder makes (4-04).
 */
final class TestPrompt
{
    public static function make(string $request): BuiltPrompt
    {
        return PromptBuilder::for(new PromptSpec('test', 'Reply with JSON.'))->request($request, 200000)->build();
    }
}
