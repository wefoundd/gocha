<?php

namespace App\Services\Ai\Pipeline;

use App\Jobs\Ai\PurgeAiDerivedData;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The one place that decides AI consent (4-02, docs/design/ai-consent.md).
 * Nothing else reads the user's AI switch or consent version:
 * AiConsentArchitectureTest fails when another class calls
 * User::allowsAiProcessing() or talks to the OpenAI client without asking here.
 *
 * Three questions, always for a named feature:
 * - canProcessContentOf(sender, feature): may this person's content be put in a prompt?
 * - canShowOutputTo(viewer, feature):     may this person be shown what the model wrote?
 * - canTrigger(user, feature):            may this person start the feature for themselves?
 *
 * The answer is "their switch is on and the wording they agreed to is at least
 * the version the feature needs" (`gocha.ai.consent.feature_versions`). What
 * shipped before 4-02 needs version 1, so it keeps working on the consent
 * people already gave; the new always-on features need version 2.
 */
class AiConsent
{
    /** Features that are not pipeline features (those are in AiFeature). */
    public const TRANSLATION = 'translation';

    public const TRANSCRIPTION = 'transcription';

    public const BUSINESS_DRAFT = 'business_draft';

    public const CATCH_UP = AiFeature::CATCH_UP;

    public const ASSISTANT_CHAT = AiFeature::ASSISTANT_CHAT;

    /** The wording shipped before 4-02: translation, Catch Up and Gocha AI send text to OpenAI. */
    public const FIRST_VERSION = 1;

    /** The always-on wording (draft, needs lawyer review). */
    public const ALWAYS_ON_VERSION = 2;

    // ------------------------------------------------------------ decisions

    /** May this person's content (their messages, voice notes, files) go to the model for this feature? */
    public function canProcessContentOf(?User $sender, string $feature): bool
    {
        return $this->agreedVersion($sender) >= $this->featureVersion($feature);
    }

    /** May this person be shown AI output of this feature? */
    public function canShowOutputTo(?User $viewer, string $feature): bool
    {
        return $this->agreedVersion($viewer) >= $this->featureVersion($feature);
    }

    /**
     * May this person start the feature for themselves (their own content in,
     * the answer back to them)? Also the rule for work the pipeline does for a
     * person, and for a business owner's own website and menu files.
     */
    public function canTrigger(?User $user, string $feature): bool
    {
        return $this->canProcessContentOf($user, $feature) && $this->canShowOutputTo($user, $feature);
    }

    /** May this message be put in a prompt of this feature? Decided by its sender. */
    public function canProcessMessage(Message $message, string $feature): bool
    {
        $sender = $message->relationLoaded('sender') ? $message->sender : $message->sender()->first();

        return $this->canProcessContentOf($sender instanceof User ? $sender : null, $feature);
    }

    /**
     * The messages a prompt of this feature may contain: only those whose sender agreed.
     *
     * @param  Collection<int, Message>  $messages
     * @return Collection<int, Message>
     */
    public function filterMessages(Collection $messages, string $feature): Collection
    {
        return $messages->filter(fn (Message $message) => $this->canProcessMessage($message, $feature))->values();
    }

    /**
     * May this message start background AI work at all (the pipeline hook)?
     * True when its sender agreed to any scope; each consumer then asks the
     * feature questions above for what it puts in a prompt.
     */
    public function messageMayStartWork(Message $message): bool
    {
        $sender = $message->relationLoaded('sender') ? $message->sender : $message->sender()->first();

        return $this->agreedVersion($sender instanceof User ? $sender : null) >= self::FIRST_VERSION;
    }

    /**
     * The same question as canTrigger, read from the database again. For the
     * moment just before a result is stored: consent may have been withdrawn
     * while the model was answering.
     */
    public function stillAllows(int $userId, string $feature): bool
    {
        return $this->canTrigger(User::query()->find($userId), $feature);
    }

    // ------------------------------------------------------------- versions

    /** 0 when AI is off; otherwise the wording the person agreed to (at least 1). */
    public function agreedVersion(?User $user): int
    {
        if ($user === null || ! $user->allowsAiProcessing()) {
            return 0;
        }

        // On without a recorded version: agreed before versions existed.
        return max(self::FIRST_VERSION, (int) ($user->ai_consent_version ?? self::FIRST_VERSION));
    }

    /** The wording the app asks for today. */
    public function requiredVersion(): int
    {
        $latest = max(self::FIRST_VERSION, (int) config('gocha.ai.consent.latest_version', self::FIRST_VERSION));

        return min($latest, max(self::FIRST_VERSION, (int) config('gocha.ai.consent.required_version', self::FIRST_VERSION)));
    }

    /** The lowest consent version a feature needs. Unknown features need the newest scope. */
    public function featureVersion(string $feature): int
    {
        $version = config('gocha.ai.consent.feature_versions.'.$feature)
            ?? config('gocha.ai.consent.default_version', self::ALWAYS_ON_VERSION);

        return max(self::FIRST_VERSION, (int) $version);
    }

    /** AI is on, but on an older wording than the app asks for now. */
    public function isOutdated(User $user): bool
    {
        $agreed = $this->agreedVersion($user);

        return $agreed > 0 && $agreed < $this->requiredVersion();
    }

    /** Show the one-time "what changed" sheet? Not again after "Not now" for the same version. */
    public function shouldReask(User $user): bool
    {
        return $this->isOutdated($user)
            && (int) ($user->ai_consent_reask_deferred_version ?? 0) < $this->requiredVersion();
    }

    /**
     * What the app needs to show the right wording and the re-ask sheet (`user.aiConsent` in /api/me).
     *
     * @return array{enabled: bool, version: int|null, agreedAt: string|null, requiredVersion: int, upToDate: bool, reask: bool}
     */
    public function statusPayload(User $user): array
    {
        $agreed = $this->agreedVersion($user);

        return [
            'enabled' => $agreed > 0,
            'version' => $agreed > 0 ? $agreed : null,
            'agreedAt' => $agreed > 0 ? $user->ai_consent_version_agreed_at?->toIso8601String() : null,
            'requiredVersion' => $this->requiredVersion(),
            'upToDate' => $agreed >= $this->requiredVersion(),
            'reask' => $this->shouldReask($user),
        ];
    }

    // -------------------------------------------------------------- changes

    /**
     * The person turned AI on, or agreed to a newer wording.
     *
     * @param  int|null  $shownVersion  the wording the app showed. Null is an app
     *                                  from before 4-02, which showed version 1.
     */
    public function grant(User $user, ?int $shownVersion = null): void
    {
        $version = min($this->requiredVersion(), max(self::FIRST_VERSION, $shownVersion ?? self::FIRST_VERSION));
        // Never lowered by a second tap from an older app.
        $version = max($version, $this->agreedVersion($user));

        $changes = ['ai_features_enabled' => true, 'ai_consent_decided_at' => now()];
        if ($version !== $this->agreedVersion($user) || $user->ai_consent_version === null) {
            $changes['ai_consent_version'] = $version;
            $changes['ai_consent_version_agreed_at'] = now();
        }
        $user->forceFill($changes)->save();
    }

    /**
     * The person turned AI off. From this save on every question above answers
     * no for them, also in jobs that were already queued (they ask again when
     * they run). Their derived data is deleted by a job after the commit.
     */
    public function withdraw(User $user): void
    {
        $user->forceFill([
            'ai_features_enabled' => false,
            'ai_consent_decided_at' => now(),
            'ai_consent_version' => null,
            'ai_consent_version_agreed_at' => null,
            'ai_consent_reask_deferred_version' => null,
        ])->save();

        PurgeAiDerivedData::dispatch((int) $user->id)->afterCommit();
    }

    /** "Not now" on the re-ask sheet: keep what they agreed to and do not show the sheet again for this version. */
    public function deferReask(User $user): void
    {
        if (! $this->isOutdated($user)) {
            return;
        }

        $user->forceFill(['ai_consent_reask_deferred_version' => $this->requiredVersion()])->save();
    }
}
