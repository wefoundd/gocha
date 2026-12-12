<?php

namespace App\Services\Ai\Output;

/**
 * The output rules of one feature's JSON answer (4-04): the schema, the text
 * rules for its strings, and which fields are references to prompt entries.
 *
 * Paths are dotted, with "*" for any list position: "items.*.name".
 */
final class OutputSpec
{
    /**
     * @param  array<string, mixed>  $schema  see JsonSchema
     * @param  TextRules  $text  rules for every string without its own entry in $fields
     * @param  array<string, TextRules>  $fields  rules by path
     * @param  list<string>  $references  paths whose value must be a reference the prompt showed (BuiltPrompt::$references)
     */
    public function __construct(
        public readonly array $schema,
        public readonly TextRules $text = new TextRules(),
        public readonly array $fields = [],
        public readonly array $references = [],
    ) {
    }
}
