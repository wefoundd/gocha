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
     * The classes approved to hold the OpenAI client, each with the AiConsent
     * decisions it must make itself (called as `$this->consent->name(`). The
     * rule each one applies is in docs/design/ai-consent.md section 2; taking
     * one of these calls out of the class fails the test.
     */
    private const MODEL_CALLERS = [
        // Reader may trigger; each message by its sender; reader and every sender asked again before storing.
        // 4-05: also transcripts only of senders who allow transcription, shown only to a reader who may see them.
        'Services/CatchUp/CatchUpBriefGenerator.php' => ['canTrigger', 'filterMessages', 'stillAllowsContentOf', 'canProcessContentOf', 'canShowOutputTo'],
        // 4-05 overall summary: the reader may trigger (it reads only their own briefs); asked again (row locked) before storing.
        'Services/CatchUp/CatchUpOverviewGenerator.php' => ['canTrigger', 'stillAllows'],
        // The user's own chat with the assistant.
        'Services/GochaAi/GochaAiChatService.php' => ['canTrigger'],
        // Viewer may see output; sender before a call and before showing a stored one; sender again before storing.
        'Services/Locale/MessageTranslationService.php' => ['canShowOutputTo', 'canProcessMessage', 'stillAllows'],
        // Sender at queue and job start; sender again before storing; viewer at read time.
        'Services/Chat/VoiceTranscriptionService.php' => ['canProcessContentOf', 'stillAllows', 'canShowOutputTo'],
        // The listing owner is sender and viewer.
        'Services/Business/Extraction/BusinessDraftService.php' => ['canTrigger'],
        // 4-03 index: each message by its sender, only what was sent after they agreed (unless the owner
        // allowed a backfill); the sender and their agreement time again (row locked) before storing.
        'Services/Ai/Retrieval/RetrievalIndexer.php' => ['filterMessages', 'filterMessagesSentSinceAgreement', 'stillAllowsContentOf', 'contentCoveredSince'],
        // 4-03 search: the asker may trigger; sender consent in SQL and again for every result, at query time.
        'Services/Ai/Retrieval/RetrievalSearch.php' => ['canTrigger', 'whereSenderAllows', 'canProcessMessage'],
        // 4-07 suggested replies: the reader may trigger and may see Catch Up output (the flag comes from it);
        // the question's sender must allow it; other lines only of senders who allow it; reader and every
        // sender in the prompt asked again (rows locked) before storing.
        'Services/SuggestedReplies/SuggestedReplyService.php' => ['canTrigger', 'canShowOutputTo', 'canProcessContentOf', 'filterMessages', 'stillAllowsContentOf'],
        // 4-10 business assistant: only the customer's own messages are in the prompt (with the
        // business's public profile and catalog), so the customer must trigger it; asked again
        // (row locked) before the answer is stored.
        'Services/Business/Assistant/BusinessAssistantResponder.php' => ['canTrigger', 'stillAllows'],
    ];

    /**
     * Approved to hold the client without a consent decision, because they send
     * no person's content at all: only made-up text that ships in the repository.
     * Adding a file here is a review point like MODEL_CALLERS.
     */
    private const SYNTHETIC_DATA_CALLERS = [
        // 4-06 `gocha:ai-eval attention --live`: the labelled fixture's invented conversations.
        'Services/CatchUp/Attention/Eval/AttentionEvaluator.php',
        // 4-07 `gocha:ai-eval suggested-replies --live`: the fixture's invented chats.
        'Services/SuggestedReplies/Eval/SuggestedReplyEvaluator.php',
        // 4-10 `gocha:ai-eval business-assistant --live`: the fixture's invented businesses and questions.
        'Services/Business/Assistant/Eval/BusinessAssistantEvaluator.php',
    ];

    /**
     * The only files in app/ that may use a SYNTHETIC_DATA_CALLERS class (PR
     * #122 review): the exemption covers the file, so its callers are pinned
     * too. AiEvalCommand refuses `--live` in production and for a fixture
     * outside resources/ai-eval/.
     */
    private const SYNTHETIC_DATA_CALLER_USERS = [
        'Services/CatchUp/Attention/Eval/AttentionEvaluator.php' => ['Console/Commands/AiEvalCommand.php'],
        'Services/SuggestedReplies/Eval/SuggestedReplyEvaluator.php' => ['Console/Commands/AiEvalCommand.php'],
        'Services/Business/Assistant/Eval/BusinessAssistantEvaluator.php' => ['Console/Commands/AiEvalCommand.php'],
    ];

    /** The client itself and files that only name it in a comment. */
    private const CLIENT_INFRASTRUCTURE = [
        'Services/Ai/MeteredOpenAiClient.php',
        'Services/Ai/AiCircuitBreaker.php',
        'Services/Ai/Pipeline/AiReservation.php',
        'Services/Ai/Pipeline/AiPipelineConsumer.php',
    ];

    /**
     * Where OpenAI lives or its key: the host, the key's env names (Infisical
     * stores OPEN_AI_API_KEY), the key and base URL config, the whole
     * `gocha.openai` array (which holds the key) and `services.openai`.
     * `gocha.openai.model` and the timeouts may be read anywhere.
     */
    private const OPENAI_ACCESS = '/openai\.com|OPEN_?AI_(API_)?KEY|OPEN_?AI_BASE_URL|env\(\s*[\'"]OPEN_?AI|gocha\.openai\.(api_key|base_url|key|url|organization)|gocha\.openai[\'"]|\[\s*[\'"]openai[\'"]\s*\]|services\.openai/i';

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
        $missing = [];
        foreach ($this->appFiles() as $path => $source) {
            if (! str_contains($source, 'MeteredOpenAiClient') || in_array($path, self::CLIENT_INFRASTRUCTURE, true)) {
                continue;
            }
            if (in_array($path, self::SYNTHETIC_DATA_CALLERS, true)) {
                // It may not read users or messages either: nothing of a person can reach it.
                $this->assertDoesNotMatchRegularExpression('/App\\\\Models\\\\|DB::|->user\(/', $source, $path.' must stay free of user data.');

                continue;
            }
            if (! array_key_exists($path, self::MODEL_CALLERS)) {
                $unapproved[] = $path;

                continue;
            }
            foreach (self::MODEL_CALLERS[$path] as $method) {
                if (preg_match('/\$this->consent->'.preg_quote($method, '/').'\(/', $source) !== 1) {
                    $missing[] = $path.' '.$method;
                }
            }
        }

        $this->assertSame([], $unapproved, 'A new class uses MeteredOpenAiClient. It must ask AiConsent, then be added to MODEL_CALLERS.');
        $this->assertSame([], $missing, 'An approved model caller no longer makes an AiConsent decision it must make.');

        foreach (array_keys(self::MODEL_CALLERS) as $path) {
            $this->assertArrayHasKey($path, $this->appFiles(), 'MODEL_CALLERS names a file that is gone: '.$path);
        }
    }

    public function test_only_the_eval_command_uses_a_synthetic_data_caller(): void
    {
        foreach (self::SYNTHETIC_DATA_CALLERS as $path) {
            $this->assertArrayHasKey($path, self::SYNTHETIC_DATA_CALLER_USERS, $path.' needs its approved callers listed.');
            $class = pathinfo($path, PATHINFO_FILENAME);
            $users = [];
            foreach ($this->appFiles() as $file => $source) {
                if ($file !== $path && preg_match('/\b'.preg_quote($class, '/').'\b/', $source) === 1) {
                    $users[] = $file;
                }
            }

            $this->assertSame(
                self::SYNTHETIC_DATA_CALLER_USERS[$path],
                $users,
                $class.' sends without asking consent, so only its approved callers may use it.',
            );
        }
    }

    public function test_every_required_decision_is_a_real_ai_consent_method(): void
    {
        $consent = $this->appFiles()['Services/Ai/Pipeline/AiConsent.php'];
        foreach (self::MODEL_CALLERS as $path => $methods) {
            $this->assertNotSame([], $methods, $path);
            foreach ($methods as $method) {
                $this->assertMatchesRegularExpression('/public function '.preg_quote($method, '/').'\(/', $consent, $path.' must call AiConsent::'.$method);
            }
        }
    }

    public function test_nothing_reaches_openai_around_the_client(): void
    {
        $offenders = [];
        foreach ($this->appFiles() as $path => $source) {
            if (in_array($path, self::OPENAI_CONFIG_READERS, true)) {
                continue;
            }
            if (preg_match(self::OPENAI_ACCESS, $source)) {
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
