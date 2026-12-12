<?php

namespace App\Services\Ai\Prompt;

/**
 * One finished prompt (PromptBuilder::build()). Besides the messages it keeps
 * what the output validator needs: which message references the model was
 * shown, and the untrusted text it was given.
 */
final class BuiltPrompt
{
    /**
     * @param  list<array{role: string, content: string|list<array<string, mixed>>}>  $messages
     * @param  list<string>  $references  the ids the model saw, as written in the prompt ("m12")
     * @param  string  $dataText  everything in the prompt we did not write (data blocks, history, the request), as sent
     * @param  array<string, array{chars: int, truncated: bool}>  $blocks  sizes by label, for logs
     */
    public function __construct(
        public readonly PromptSpec $spec,
        public readonly string $nonce,
        public readonly array $messages,
        public readonly array $references,
        public readonly string $dataText,
        public readonly array $blocks,
    ) {
    }

    public function system(): string
    {
        return (string) $this->messages[0]['content'];
    }

    public function hasReference(string $reference): bool
    {
        return in_array($reference, $this->references, true);
    }

    /**
     * The message id behind a reference the model returned, or null when the
     * model was never shown it.
     */
    public function messageId(mixed $reference): ?int
    {
        if (! is_string($reference) || ! $this->hasReference($reference) || $reference[0] !== PromptBuilder::MESSAGE_REFERENCE) {
            return null;
        }

        return (int) substr($reference, 1);
    }

    /**
     * What may be logged about this prompt: names and sizes, never content.
     *
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        return [
            'feature' => $this->spec->feature,
            'blocks' => $this->blocks,
            'references' => count($this->references),
        ];
    }
}
