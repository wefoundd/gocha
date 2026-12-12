<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Prompts have one home (4-04, docs/design/ai-prompt-safety.md). These checks
 * read the source of `app/` and fail when a new code path writes a system
 * message by hand or sends a prompt that did not come from PromptBuilder.
 */
class AiPromptArchitectureTest extends TestCase
{
    private const BUILDER = 'Services/Ai/Prompt/PromptBuilder.php';

    private const CLIENT = 'Services/Ai/MeteredOpenAiClient.php';

    public function test_only_the_prompt_builder_writes_a_system_message(): void
    {
        $offenders = [];
        foreach ($this->appFiles() as $path => $source) {
            if ($path !== self::BUILDER && preg_match('/[\'"]role[\'"]\s*=>\s*[\'"](system|developer)[\'"]/', $source) === 1) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'Build the prompt with App\Services\Ai\Prompt\PromptBuilder instead of writing a system message.');
    }

    public function test_every_chat_call_sends_a_prompt_from_the_builder(): void
    {
        $offenders = [];
        foreach ($this->appFiles() as $path => $source) {
            if ($path === self::CLIENT || preg_match('/->(chatJson|chatText|chatJsonFor|chatToolsFor|structuredJson)\s*\(/', $source) !== 1) {
                continue;
            }
            // ExtractionPrompt is the builder's wrapper for business extraction.
            if (! str_contains($source, 'PromptBuilder::for(') && ! str_contains($source, 'ExtractionPrompt::')) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'A class that calls the model builds its prompt with PromptBuilder.');
    }

    public function test_the_chat_methods_of_the_client_take_only_a_built_prompt(): void
    {
        // The type rule behind the text check above: a BuiltPrompt only comes from PromptBuilder.
        $client = new \ReflectionClass(\App\Services\Ai\MeteredOpenAiClient::class);
        foreach (['chatJson' => 0, 'chatText' => 0, 'chatJsonFor' => 1, 'chatToolsFor' => 1, 'structuredJson' => 0] as $method => $position) {
            $type = $client->getMethod($method)->getParameters()[$position]->getType();
            $this->assertSame(\App\Services\Ai\Prompt\BuiltPrompt::class, (string) $type, $method);
        }
        foreach ($client->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getParameters() as $parameter) {
                $this->assertNotSame('messages', $parameter->getName(), $method->getName().' takes raw messages.');
            }
        }
    }

    public function test_only_aigate_and_the_breaker_pause_the_tool_guard_for_bookkeeping(): void
    {
        $callers = [];
        foreach ($this->appFiles() as $path => $source) {
            if (str_contains($source, 'ToolSideEffectGuard::bookkeeping(')) {
                $callers[] = $path;
            }
        }

        $this->assertSame(['Services/Ai/AiCircuitBreaker.php', 'Services/Ai/Pipeline/AiGate.php'], $callers);
    }

    public function test_the_tool_framework_holds_no_action(): void
    {
        // The modes are a closed list of two. A third one is a design change, not an edit.
        $modes = (new \ReflectionClass(\App\Services\Ai\Tools\ToolMode::class))->getConstants();
        $this->assertSame(['readOnly', 'draftOnly'], array_values(array_filter($modes, 'is_string')));
        $this->assertSame(['readOnly', 'draftOnly'], array_keys(\App\Services\Ai\Tools\ToolMode::PREFIXES));
    }

    /**
     * @return array<string, string>
     */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 2).'/app/';
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root)))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
