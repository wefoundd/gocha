<?php

namespace App\Services\Ai\Prompt;

use InvalidArgumentException;

/**
 * What is fixed about one AI feature's prompt (4-04): its name for the logs,
 * its system prompt, and the JSON schema of its answer when it has one.
 *
 * The system prompt is written by us: a constant, or built from config. It
 * never contains anything a user, a business, a website, a file or the model
 * wrote; that goes through PromptBuilder's data methods.
 */
final class PromptSpec
{
    /**
     * @param  string  $feature  short name for logs, for example "catch-up"
     * @param  string  $system  the fixed instructions
     * @param  array<string, mixed>|null  $schema  JSON schema of the answer (strict Structured Outputs subset), or null for free text
     * @param  string|null  $schemaName  name sent with the schema
     */
    public function __construct(
        public readonly string $feature,
        public readonly string $system,
        public readonly ?array $schema = null,
        public readonly ?string $schemaName = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9-]{1,40}$/', $feature) !== 1) {
            throw new InvalidArgumentException('A prompt feature name is lower-case letters, digits and dashes.');
        }
        if (trim($system) === '') {
            throw new InvalidArgumentException('A prompt needs a system prompt.');
        }
        if ($schema !== null && ($schemaName === null || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $schemaName) !== 1)) {
            throw new InvalidArgumentException('A prompt schema needs a name.');
        }
    }

    /**
     * The `response_format` of a strict Structured Outputs call, or null.
     *
     * @return array<string, mixed>|null
     */
    public function responseFormat(): ?array
    {
        return $this->schema === null ? null : [
            'type' => 'json_schema',
            'json_schema' => ['name' => $this->schemaName, 'strict' => true, 'schema' => $this->schema],
        ];
    }
}
