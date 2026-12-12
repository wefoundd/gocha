<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Ai\Output\JsonSchema;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\Tools\ToolRejectedException;
use App\Services\GochaAi\FindIt\FindItResults;
use App\Services\GochaAi\FindIt\FindMessagesTool;
use Tests\TestCase;

/**
 * 4-08 review H1: the tool schema sent to OpenAI (strict mode) carries only
 * the keywords strict mode takes; the full schema stays on our side and still
 * refuses arguments over its limits.
 */
class ToolWireSchemaTest extends TestCase
{
    private const UNSUPPORTED = ['maxLength', 'minLength', 'pattern', 'format', 'minimum', 'maximum', 'maxItems', 'minItems', 'multipleOf', 'default'];

    public function test_the_wire_schema_drops_unsupported_keywords_at_every_depth(): void
    {
        $wire = ToolRegistry::wireSchema([
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'query' => ['type' => 'string', 'maxLength' => 200, 'minLength' => 2, 'pattern' => '^\w+$', 'description' => 'words'],
                'when' => ['type' => ['string', 'null'], 'format' => 'date', 'maxLength' => 10],
                'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9, 'default' => 3],
                'kind' => ['type' => 'string', 'enum' => ['a', 'b']],
                'tags' => [
                    'type' => 'array', 'maxItems' => 5, 'minItems' => 1,
                    'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string', 'maxLength' => 20]], 'required' => ['label']],
                ],
            ],
            'required' => ['query', 'when', 'tags'],
        ]);

        $this->assertNoUnsupported($wire);
        $this->assertSame('words', $wire['properties']['query']['description']);
        $this->assertSame(['query', 'when', 'count', 'kind', 'tags'], $wire['required']);
        $this->assertFalse($wire['additionalProperties']);
        // Optional properties become nullable, enums included.
        $this->assertSame(['integer', 'null'], $wire['properties']['count']['type']);
        $this->assertSame(['string', 'null'], $wire['properties']['kind']['type']);
        $this->assertSame(['a', 'b', null], $wire['properties']['kind']['enum']);
        // A required property keeps its own type.
        $this->assertSame('string', $wire['properties']['query']['type']);
        // Nested objects meet the same rules.
        $this->assertSame(['label'], $wire['properties']['tags']['items']['required']);
        $this->assertFalse($wire['properties']['tags']['items']['additionalProperties']);
    }

    public function test_find_messages_goes_out_without_limits_and_keeps_them_on_our_side(): void
    {
        $tool = new FindMessagesTool(app(RetrievalSearch::class), app(FindItResults::class));
        $registry = (new ToolRegistry())->register($tool);

        $sent = $registry->definitions()[0]['function'];
        $this->assertTrue($sent['strict']);
        $this->assertNoUnsupported($sent['parameters']);
        $this->assertSame(['query', 'sender', 'sentAfter', 'sentBefore', 'kind'], $sent['parameters']['required']);

        // The full schema still has its limits and refuses an over-long argument.
        $tooLong = ['query' => str_repeat('a', 201), 'sender' => null, 'sentAfter' => null, 'sentBefore' => null, 'kind' => null];
        $this->assertFalse(JsonSchema::conforms($tooLong, $tool->parameters()));
        $this->assertTrue(JsonSchema::conforms($tooLong, $sent['parameters']));

        try {
            $registry->call(FindMessagesTool::NAME, $tooLong, new ToolContext(new User(), 'test'));
            $this->fail('An over-long argument ran the tool.');
        } catch (ToolRejectedException $e) {
            $this->assertSame(ToolRejectedException::INVALID_ARGUMENTS, $e->reason);
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertNoUnsupported(array $schema, string $path = '$'): void
    {
        foreach ($schema as $key => $value) {
            if ($path !== '$.properties' && ! str_ends_with($path, '.properties')) {
                $this->assertNotContains($key, self::UNSUPPORTED, $path.'.'.$key);
            }
            if (is_array($value)) {
                $this->assertNoUnsupported($value, $path.'.'.$key);
            }
        }
    }
}
