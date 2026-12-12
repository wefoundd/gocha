<?php

namespace App\Services\Ai\Tools;

use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\PromptBuilder;

/**
 * The tool rounds of one assistant turn (4-08, docs/design/ai-pipeline.md
 * section 16). A BuiltPrompt is fixed when it is built; the turns the model
 * and the tools add afterwards are kept here, and only in two shapes:
 *
 * - the model's own tool calls, cut to a registered-looking name, a safe id
 *   and arguments re-encoded from the decoded JSON (never its free text);
 * - each call's answer, which is always ToolResult::forModel(): cleaned,
 *   capped, JSON-encoded data, like a dataJson block.
 *
 * Nobody can put a system message, a user message or raw text in here. The
 * client sends the prompt's messages first and these after them.
 *
 * It also keeps the message references the tools returned ("m12"): the only
 * references the final answer may cite (OutputValidator::json's
 * $toolReferences). They are added by the tool's caller from what the tool
 * returned, never read from the model's text.
 */
final class ToolTranscript
{
    /** @var list<array<string, mixed>> */
    private array $messages = [];

    /** @var array<string, true> */
    private array $references = [];

    /** @var array<string, true> */
    private array $pending = [];

    private int $rounds = 0;

    /**
     * The calls of one model answer. Returns them as they will be answered:
     * each with a safe id, the name as given (unknown names are refused by
     * ToolRegistry::call later) and the arguments as decoded JSON or null.
     *
     * @param  list<array{id?: mixed, name?: mixed, arguments?: mixed}>  $calls  as the client parsed them
     * @return list<array{id: string, name: string, arguments: array<string, mixed>|null}>
     */
    public function addModelCalls(array $calls): array
    {
        $out = [];
        $wire = [];
        foreach (array_values($calls) as $position => $call) {
            $id = is_string($call['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $call['id']) === 1
                ? $call['id']
                : 'call_'.($this->rounds + 1).'_'.($position + 1);
            if (isset($this->pending[$id]) || in_array($id, array_column($out, 'id'), true)) {
                $id = 'call_'.($this->rounds + 1).'_'.($position + 1).'_'.bin2hex(random_bytes(3));
            }
            $name = is_string($call['name'] ?? null) && preg_match('/^[a-z][a-z0-9_]{2,48}$/', $call['name']) === 1
                ? $call['name']
                : 'unknown';
            $arguments = $call['arguments'] ?? null;
            if (is_string($arguments)) {
                $arguments = strlen($arguments) > 20000 ? null : json_decode($arguments, true, 16);
            }
            $arguments = is_array($arguments) ? $arguments : null;

            $out[] = ['id' => $id, 'name' => $name, 'arguments' => $arguments];
            $wire[] = [
                'id' => $id,
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    // Re-encoded from the decoded value: what goes back is JSON, not the model's text.
                    'arguments' => (string) json_encode($arguments ?? (object) [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                ],
            ];
            $this->pending[$id] = true;
        }

        if ($wire !== []) {
            $this->rounds++;
            $this->messages[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => $wire];
        }

        return $out;
    }

    /**
     * The answer to one call. Every call of a round must be answered before
     * the next request, or the provider refuses it.
     *
     * @param  list<int>  $messageIds  the messages this result showed the model (each becomes a citable ref)
     */
    public function addResult(string $callId, ToolResult $result, array $messageIds = [], int $maxStringChars = 2000): void
    {
        if (! isset($this->pending[$callId])) {
            throw new \LogicException('A tool result answers a call of the last round.');
        }
        unset($this->pending[$callId]);

        $this->messages[] = ['role' => 'tool', 'tool_call_id' => $callId, 'content' => $result->forModel($maxStringChars)];
        foreach ($messageIds as $id) {
            if (is_int($id) && $id > 0) {
                $this->references[PromptBuilder::messageReference($id)] = true;
            }
        }
    }

    public function rounds(): int
    {
        return $this->rounds;
    }

    public function isComplete(): bool
    {
        return $this->pending === [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * The refs the tools returned to the model ("m12").
     *
     * @return list<string>
     */
    public function references(): array
    {
        return array_keys($this->references);
    }

    /**
     * The size a budget estimate is taken for: the prompt, these turns and
     * the tool definitions, as the client will send them.
     *
     * @param  list<array<string, mixed>>  $tools
     */
    public function promptBytes(BuiltPrompt $prompt, array $tools): int
    {
        return strlen((string) json_encode(
            [...$prompt->messages, ...$this->messages],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        )) + ($tools === [] ? 0 : strlen((string) json_encode($tools, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }
}
