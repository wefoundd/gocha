<?php

namespace App\Services\Ai\Tools;

use App\Services\Ai\Prompt\UntrustedText;

/**
 * The answer of one tool call: data, a draft, or a failure code.
 */
final class ToolResult
{
    /**
     * @param  array<string|int, mixed>|null  $data
     */
    private function __construct(
        public readonly ?array $data,
        public readonly ?ToolDraft $draft,
        public readonly ?string $failure,
    ) {
    }

    /**
     * @param  array<string|int, mixed>  $data
     */
    public static function data(array $data): self
    {
        return new self($data, null, null);
    }

    public static function draft(ToolDraft $draft): self
    {
        return new self(null, $draft, null);
    }

    /**
     * @param  string  $code  a fixed code such as "not_found", never free text
     */
    public static function failed(string $code): self
    {
        return new self(null, null, preg_match('/^[a-z][a-z0-9_]{0,40}$/', $code) === 1 ? $code : 'failed');
    }

    /**
     * The result as the content of the tool message that goes back to the
     * model. Tool results hold names, catalog text and message text: they are
     * untrusted data like any other, so they are cleaned and JSON-encoded the
     * same way (no angle brackets, no hidden characters).
     */
    public function forModel(int $maxStringChars = 2000): string
    {
        return UntrustedText::json(match (true) {
            $this->failure !== null => ['error' => $this->failure],
            $this->draft !== null => ['draft' => $this->draft->toArray(), 'note' => 'Shown to the user for confirmation. Nothing was ordered, booked, sent or paid.'],
            default => ['data' => $this->data],
        }, $maxStringChars);
    }
}
