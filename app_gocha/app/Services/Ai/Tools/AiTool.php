<?php

namespace App\Services\Ai\Tools;

/**
 * One thing the model may ask for (4-04, docs/design/ai-prompt-safety.md
 * section 4). A tool reads, or it prepares a draft the person must confirm
 * in the app. There is no third kind: nothing the model calls can send a
 * message, pay, confirm an order or change a setting.
 *
 * A tool reads as the person in ToolContext and returns only what that
 * person may see. It never writes: ToolRegistry runs it inside
 * ToolSideEffectGuard.
 */
interface AiTool
{
    /** READ_ONLY names start with search_, get_, list_ or find_; DRAFT_ONLY names with draft_. */
    public function name(): string;

    /** Fixed words for the model. */
    public function description(): string;

    /** ToolMode::READ_ONLY or ToolMode::DRAFT_ONLY. */
    public function mode(): string;

    /**
     * The fixed JSON schema of the arguments: an object with
     * additionalProperties false and every property required, strings and
     * lists bounded (maxLength, maxItems).
     *
     * @return array<string, mixed>
     */
    public function parameters(): array;

    /**
     * @param  array<string, mixed>  $arguments  already checked against parameters()
     */
    public function run(array $arguments, ToolContext $context): ToolResult;
}
