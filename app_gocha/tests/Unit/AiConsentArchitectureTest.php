<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * AI consent has one home (4-02, docs/design/ai-consent.md). These checks
 * read the source of `app/` and fail when a new code path could send a
 * person's content to the model, or show them AI output, without asking
 * App\Services\Ai\Pipeline\AiConsent.
 *
 * Adding an AI feature: ask AiConsent in the class that talks to the client,
 * then add the class to MODEL_CALLERS below. That edit is the review point.
 */
class AiConsentArchitectureTest extends TestCase
{
    /** The only files that may read the user's AI switch or consent version. */
    private const CONSENT_READERS = [
        'Models/User.php',
        'Services/Ai/Pipeline/AiConsent.php',
    ];

    /**
     * The classes approved to hold the OpenAI client. Each one must ask
     * AiConsent itself; the rule it applies is in docs/design/ai-consent.md.
     */
    private const MODEL_CALLERS = [
        'Services/CatchUp/CatchUpBriefGenerator.php',
        'Services/GochaAi/GochaAiChatService.php',
        'Services/Locale/MessageTranslationService.php',
        'Services/Chat/VoiceTranscriptionService.php',
        'Services/Business/Extraction/BusinessDraftService.php',
    ];

    /** The client itself and files that only name it in a comment. */
    private const CLIENT_INFRASTRUCTURE = [
        'Services/Ai/MeteredOpenAiClient.php',
        'Services/Ai/AiCircuitBreaker.php',
        'Services/Ai/Pipeline/AiReservation.php',
        'Services/Ai/Pipeline/AiPipelineConsumer.php',
    ];

    /** The files that may know where OpenAI lives or hold its key. */
    private const OPENAI_CONFIG_READERS = [
        'Services/Ai/MeteredOpenAiClient.php',
    ];

    public function test_only_ai_consent_reads_the_users_ai_switch(): void
    {
        $offenders = [];
        foreach ($this->appFiles() as $path => $source) {
            if (in_array($path, self::CONSENT_READERS, true)) {
                continue;
            }
            if (preg_match('/allowsAiProcessing\s*\(|ai_features_enabled|ai_consent_version|ai_consent_reask_deferred_version/', $source)) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'Ask App\Services\Ai\Pipeline\AiConsent instead of reading the AI switch or consent version here.');
    }

    public function test_only_approved_classes_hold_the_openai_client_and_each_asks_ai_consent(): void
    {
        $unapproved = [];
        $withoutConsent = [];
        foreach ($this->appFiles() as $path => $source) {
            if (! str_contains($source, 'MeteredOpenAiClient') || in_array($path, self::CLIENT_INFRASTRUCTURE, true)) {
                continue;
            }
            if (! in_array($path, self::MODEL_CALLERS, true)) {
                $unapproved[] = $path;

                continue;
            }
            if (preg_match('/\$this->consent->(canTrigger|canProcessContentOf|canProcessMessage|filterMessages|canShowOutputTo)\(/', $source) !== 1) {
                $withoutConsent[] = $path;
            }
        }

        $this->assertSame([], $unapproved, 'A new class uses MeteredOpenAiClient. It must ask AiConsent, then be added to MODEL_CALLERS.');
        $this->assertSame([], $withoutConsent, 'An approved model caller no longer asks AiConsent.');

        foreach (self::MODEL_CALLERS as $path) {
            $this->assertArrayHasKey($path, $this->appFiles(), 'MODEL_CALLERS names a file that is gone: '.$path);
        }
    }

    public function test_nothing_reaches_openai_around_the_client(): void
    {
        $offenders = [];
        foreach ($this->appFiles() as $path => $source) {
            if (in_array($path, self::OPENAI_CONFIG_READERS, true)) {
                continue;
            }
            if (preg_match('/api\.openai\.com|gocha\.openai\.(api_key|base_url)|services\.openai/', $source)) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'Call OpenAI through MeteredOpenAiClient (and AiConsent), never directly.');
    }

    /** @return array<string, string> path relative to app/ => source */
    private function appFiles(): array
    {
        static $files = null;
        if ($files !== null) {
            return $files;
        }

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
