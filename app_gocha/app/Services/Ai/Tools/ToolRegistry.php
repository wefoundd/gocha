<?php

namespace App\Services\Ai\Tools;

use App\Services\Ai\Output\JsonSchema;
use Illuminate\Support\Facades\Log;

/**
 * The tools a model may call (4-04, docs/design/ai-prompt-safety.md
 * section 4). The registry is the only way a tool runs:
 *
 * - register() refuses a tool that is not read-only or draft-only, that is
 *   named for an action, or whose argument schema is not fixed and bounded;
 * - call() refuses an unknown tool, arguments that do not match the schema,
 *   and more calls in a turn than allowed;
 * - the tool runs inside ToolSideEffectGuard, so it cannot write, queue,
 *   mail, notify, broadcast or call out;
 * - a read-only tool that returns a draft, or a draft tool that returns
 *   data, is refused.
 *
 * A registry is built per feature with only the tools that feature needs.
 * Logs carry the tool name, the outcome and the correlation id only.
 */
final class ToolRegistry
{
    private const MAX_PROPERTIES = 12;

    private const MAX_DEPTH = 4;

    private const MAX_STRING = 2000;

    private const MAX_ITEMS = 50;

    /** @var array<string, AiTool> */
    private array $tools = [];

    public function register(AiTool $tool): self
    {
        $name = $tool->name();
        $mode = $tool->mode();

        if (! isset(ToolMode::PREFIXES[$mode])) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_TOOL, self::safeName($name), 'a tool is readOnly or draftOnly');
        }
        if (preg_match('/^[a-z][a-z0-9_]{2,48}$/', $name) !== 1) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_TOOL, self::safeName($name), 'bad name');
        }
        $prefixed = false;
        foreach (ToolMode::PREFIXES[$mode] as $prefix) {
            $prefixed = $prefixed || str_starts_with($name, $prefix);
        }
        if (! $prefixed) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_TOOL, $name, 'the name does not fit the mode '.$mode);
        }
        if (isset($this->tools[$name])) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_TOOL, $name, 'registered twice');
        }
        $description = $tool->description();
        if (trim($description) === '' || mb_strlen($description) > 600) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_TOOL, $name, 'bad description');
        }
        $problem = self::schemaProblem($tool->parameters(), 0, true);
        if ($problem !== null) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_TOOL, $name, 'schema: '.$problem);
        }

        $this->tools[$name] = $tool;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->tools);
    }

    public function modeOf(string $name): ?string
    {
        return isset($this->tools[$name]) ? $this->tools[$name]->mode() : null;
    }

    /**
     * The `tools` array of a chat request (strict function calling).
     *
     * The parameters sent are wireSchema() of the tool's schema: only the
     * keywords strict mode accepts. The full schema (maxLength and the rest)
     * stays on our side: call() checks every argument against it.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $out = [];
        foreach ($this->tools as $tool) {
            $out[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    'strict' => true,
                    'parameters' => self::wireSchema($tool->parameters()),
                ],
            ];
        }

        return $out;
    }

    /**
     * A schema as OpenAI strict mode takes it (4-08 review, H1). Kept, at every
     * depth: type, properties, items, enum, description, anyOf, required,
     * additionalProperties. Dropped: every other keyword (maxLength,
     * minLength, pattern, format, minimum, maximum, maxItems, ...), which
     * strict mode may refuse with a 400. Every object lists all its properties
     * in `required` and allows no others; a property that was optional
     * becomes nullable instead. Limits are enforced by call() on the full
     * schema, never by the model.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function wireSchema(array $schema): array
    {
        $out = [];
        foreach (['type', 'description', 'enum'] as $key) {
            if (array_key_exists($key, $schema)) {
                $out[$key] = $schema[$key];
            }
        }
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            $out['anyOf'] = array_values(array_map(
                fn ($option) => is_array($option) ? self::wireSchema($option) : $option,
                $schema['anyOf'],
            ));
        }

        $types = (array) ($schema['type'] ?? []);
        if (in_array('object', $types, true) || isset($schema['properties'])) {
            $required = (array) ($schema['required'] ?? []);
            $properties = [];
            foreach ((array) ($schema['properties'] ?? []) as $key => $child) {
                $child = is_array($child) ? self::wireSchema($child) : $child;
                if (is_array($child) && ! in_array($key, $required, true)) {
                    $child = self::nullable($child);
                }
                $properties[$key] = $child;
            }
            $out['properties'] = $properties === [] ? new \stdClass() : $properties;
            $out['required'] = array_keys($properties);
            $out['additionalProperties'] = false;
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $out['items'] = self::wireSchema($schema['items']);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            if (! in_array('null', $types, true)) {
                $types[] = 'null';
            }
            $schema['type'] = $types;
        } elseif (isset($schema['anyOf'])) {
            $schema['anyOf'][] = ['type' => 'null'];
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    /**
     * Run one call the model asked for.
     *
     * @param  mixed  $arguments  the JSON text of the call, or the decoded object
     *
     * @throws ToolRejectedException
     */
    public function call(string $name, mixed $arguments, ToolContext $context): ToolResult
    {
        try {
            $result = $this->run($name, $arguments, $context);
        } catch (ToolRejectedException $e) {
            Log::warning('gocha.ai.tool_refused', [
                'correlation_id' => $context->correlationId,
                'tool' => $e->tool,
                'reason' => $e->reason,
                'detail' => $e->detail,
            ]);

            throw $e;
        }

        Log::info('gocha.ai.tool_call', [
            'correlation_id' => $context->correlationId,
            'tool' => $name,
            'mode' => $this->tools[$name]->mode(),
            'outcome' => $result->failure ?? ($result->draft !== null ? 'draft' : 'data'),
        ]);

        return $result;
    }

    private function run(string $name, mixed $arguments, ToolContext $context): ToolResult
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            // The name came from the model: it is not repeated in the error or the log.
            throw new ToolRejectedException(ToolRejectedException::UNKNOWN_TOOL);
        }
        if ($context->countCall() > max(1, (int) config('gocha.ai.tools.max_calls_per_turn', 4))) {
            throw new ToolRejectedException(ToolRejectedException::TOO_MANY_CALLS, $name);
        }

        if (is_string($arguments)) {
            $arguments = strlen($arguments) > 20000 ? null : json_decode($arguments, true, 16);
        }
        if (! is_array($arguments) || ! JsonSchema::conforms($arguments, $tool->parameters())) {
            throw new ToolRejectedException(ToolRejectedException::INVALID_ARGUMENTS, $name);
        }

        // Inside an open transaction, work queued "after commit" (events, jobs, mail) would
        // run when it commits, after the guard has ended. Tools run outside transactions.
        if (ToolSideEffectGuard::insideTransaction()) {
            throw new ToolRejectedException(ToolRejectedException::SIDE_EFFECT, $name, 'a tool does not run inside a transaction');
        }

        $result = ToolSideEffectGuard::run(fn () => $tool->run($arguments, $context));

        if (! $result instanceof ToolResult) {
            throw new ToolRejectedException(ToolRejectedException::WRONG_RESULT, $name);
        }
        if ($tool->mode() === ToolMode::READ_ONLY && $result->draft !== null) {
            throw new ToolRejectedException(ToolRejectedException::WRONG_RESULT, $name, 'a read-only tool returned a draft');
        }
        if ($tool->mode() === ToolMode::DRAFT_ONLY && $result->data !== null) {
            throw new ToolRejectedException(ToolRejectedException::WRONG_RESULT, $name, 'a draft tool returns a draft or a failure');
        }

        return $result;
    }

    /**
     * Why a schema is not fixed and narrow, or null when it is.
     *
     * @param  mixed  $schema
     */
    private static function schemaProblem(mixed $schema, int $depth, bool $root = false): ?string
    {
        if (! is_array($schema) || ! isset($schema['type'])) {
            return 'no type';
        }
        if ($depth > self::MAX_DEPTH) {
            return 'too deep';
        }

        $types = (array) $schema['type'];
        if (array_diff($types, ['object', 'array', 'string', 'integer', 'number', 'boolean', 'null']) !== []) {
            return 'unknown type';
        }
        if ($root && $types !== ['object']) {
            return 'the arguments are one object';
        }
        if (isset($schema['enum']) && (! is_array($schema['enum']) || $schema['enum'] === [])) {
            return 'empty enum';
        }

        if (in_array('object', $types, true)) {
            $properties = $schema['properties'] ?? null;
            if (! is_array($properties) || ($schema['additionalProperties'] ?? null) !== false) {
                return 'an object lists its properties and allows no others';
            }
            if (count($properties) > self::MAX_PROPERTIES) {
                return 'too many properties';
            }
            $required = (array) ($schema['required'] ?? []);
            if (array_diff(array_keys($properties), $required) !== [] || array_diff($required, array_keys($properties)) !== []) {
                return 'every property is required';
            }
            foreach ($properties as $key => $child) {
                if (! is_string($key) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $key) !== 1) {
                    return 'bad property name';
                }
                $problem = self::schemaProblem($child, $depth + 1);
                if ($problem !== null) {
                    return $problem;
                }
            }
        }

        if (in_array('array', $types, true)) {
            if (! isset($schema['maxItems']) || (int) $schema['maxItems'] < 1 || (int) $schema['maxItems'] > self::MAX_ITEMS) {
                return 'a list needs maxItems up to '.self::MAX_ITEMS;
            }
            $problem = self::schemaProblem($schema['items'] ?? null, $depth + 1);
            if ($problem !== null) {
                return $problem;
            }
        }

        if (in_array('string', $types, true) && ! isset($schema['enum'])
            && (! isset($schema['maxLength']) || (int) $schema['maxLength'] < 1 || (int) $schema['maxLength'] > self::MAX_STRING)) {
            return 'a string needs an enum or maxLength up to '.self::MAX_STRING;
        }

        return null;
    }

    private static function safeName(string $name): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', $name) ?? '', 0, 60);
    }
}
