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
            if ($path === self::CLIENT || preg_match('/->(chatJson|chatText|chatJsonFor|structuredJson)\s*\(/', $source) !== 1) {
                continue;
            }
            // ExtractionPrompt is the builder's wrapper for business extraction.
            if (! str_contains($source, 'PromptBuilder::for(') && ! str_contains($source, 'ExtractionPrompt::')) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'A class that calls the model builds its prompt with PromptBuilder.');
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
