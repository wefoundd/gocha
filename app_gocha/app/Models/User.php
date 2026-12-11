<?php

namespace App\Models;

use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Safety\ContentFilter;
use App\Support\AccountChannel;
use App\Support\BusinessListingStatus;
use App\Support\ProfileMode;
use App\Support\VerificationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'status',
        'bio',
        'language',
        'phone',
        'avatar_path',
        'discoverable',
        'onboarding_completed_at',
        'phone_verified_at',
        'primary_login_channel',
        'is_admin',
        'user_verification_status',
        'user_verified_at',
        'profile_mode',
        'active_business_listing_id',
        'business_chat_name',
        'business_chat_website',
        'terms_accepted_at',
        'ai_features_enabled',
        'ai_consent_decided_at',
        'ai_consent_version',
        'ai_consent_version_agreed_at',
        'ai_consent_reask_deferred_version',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'user_verified_at' => 'datetime',
        'onboarding_completed_at' => 'datetime',
        'discoverable' => 'boolean',
        'is_admin' => 'boolean',
        'password' => 'hashed',
        'terms_accepted_at' => 'datetime',
        'ai_features_enabled' => 'boolean',
        'ai_consent_decided_at' => 'datetime',
        'ai_consent_version' => 'integer',
        'ai_consent_version_agreed_at' => 'datetime',
        'ai_consent_reask_deferred_version' => 'integer',
        'ai_purge_pending_at' => 'datetime',
        'read_receipts_enabled' => 'boolean',
        'notify_messages' => 'boolean',
        'notify_previews' => 'boolean',
        'notify_sound' => 'boolean',
        'disabled_at' => 'datetime',
    ];


    protected static function booted(): void
    {
        // Mask objectionable words in text other people can see.
        static::saving(function (self $model) {
            foreach (['name', 'bio', 'status', 'business_chat_name'] as $column) {
                if ($model->isDirty($column) && is_string($model->{$column})) {
                    $model->{$column} = app(ContentFilter::class)->clean($model->{$column});
                }
            }
        });
    }

    /** The web admin sign-in (/admin), if this person has one. Not the API gate: that is is_admin. */
    public function adminAccount(): HasOne
    {
        return $this->hasOne(AdminAccount::class);
    }

    public function ownedBusinessListings(): HasMany
    {
        return $this->hasMany(BusinessListing::class, 'owner_user_id');
    }

    public function submittedBusinessListings(): HasMany
    {
        return $this->hasMany(BusinessListing::class, 'submitted_by_user_id');
    }

    public function activeBusinessListing(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class, 'active_business_listing_id');
    }

    public function verificationSubmissions(): HasMany
    {
        return $this->hasMany(VerificationSubmission::class);
    }

    public function profileCards(): HasMany
    {
        return $this->hasMany(ProfileCard::class);
    }

    public function statusItems(): HasMany
    {
        return $this->hasMany(StatusItem::class);
    }

    /**
     * Disabled by an admin (3-17): cannot sign in, every token was revoked, and
     * a request with an old session is refused (Middleware\Authenticate).
     * Set only by Services\Auth\UserDisableService.
     */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * $userIds without the disabled users, order kept. Realtime fan-out uses
     * it so a socket a disabled user still holds open hears nothing more.
     *
     * @param  array<int, int>  $userIds
     * @return list<int>
     */
    public static function withoutDisabled(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }

        $disabled = static::query()->whereIn('id', $userIds)->whereNotNull('disabled_at')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $disabled === [] ? $userIds : array_values(array_diff($userIds, $disabled));
    }

    /**
     * The raw AI switch. Do not call this to decide anything: every consent
     * decision goes through App\Services\Ai\Pipeline\AiConsent, which also
     * knows the consent version each feature needs (4-02,
     * docs/design/ai-consent.md). AiConsentArchitectureTest fails on any other caller.
     */
    public function allowsAiProcessing(): bool
    {
        return (bool) $this->ai_features_enabled;
    }

    /**
     * Whether others may learn that this user read their messages. Off also hides
     * other people's read receipts from this user, as in other messengers.
     * Null (a model built before the column was read back) counts as on, the default.
     */
    public function sendsReadReceipts(): bool
    {
        return $this->read_receipts_enabled !== false;
    }

    /**
     * Notification preferences, in the shape push (1A-08) reads them.
     *
     * - messages: send a push for new messages at all.
     * - previews: put the sender and text in the push; off sends a generic "New message".
     * - sound: play the notification sound; off delivers it silently.
     *
     * @return array{messages: bool, previews: bool, sound: bool}
     */
    public function notificationPreferences(): array
    {
        return [
            'messages' => $this->notify_messages !== false,
            'previews' => $this->notify_previews !== false,
            'sound' => $this->notify_sound !== false,
        ];
    }

    /**
     * GET/PUT /api/me/settings.
     *
     * @return array{privacy: array{readReceipts: bool, discoverable: bool}, notifications: array{messages: bool, previews: bool, sound: bool}}
     */
    public function toSettingsPayload(): array
    {
        return [
            'privacy' => [
                'readReceipts' => $this->sendsReadReceipts(),
                'discoverable' => (bool) $this->discoverable,
            ],
            'notifications' => $this->notificationPreferences(),
        ];
    }

    public function needsOnboarding(): bool
    {
        return $this->onboarding_completed_at === null;
    }

    public function isUserVerified(): bool
    {
        return $this->user_verification_status === VerificationStatus::VERIFIED;
    }

    public function isBusinessProfileMode(): bool
    {
        return $this->profile_mode === ProfileMode::BUSINESS;
    }

    public function chatDisplayName(): string
    {
        if ($this->isBusinessProfileMode()) {
            return $this->business_chat_name
                ?: $this->activeBusinessListing?->name
                ?: $this->publicDisplayName();
        }

        return $this->publicDisplayName();
    }

    public function effectiveVerificationStatus(): string
    {
        if ($this->isBusinessProfileMode() && $this->activeBusinessListing) {
            $businessStatus = $this->activeBusinessListing->verification_status;
            if ($businessStatus === VerificationStatus::VERIFIED) {
                return VerificationStatus::VERIFIED;
            }
        }

        return $this->user_verification_status;
    }

    public function loginLabel(): string
    {
        if ($this->primary_login_channel === AccountChannel::PHONE && $this->phone) {
            return $this->phone;
        }

        return $this->email ?? $this->phone ?? 'Gocha account';
    }

    public function publicDisplayName(): string
    {
        $name = trim((string) ($this->name ?? ''));

        return $name !== '' ? $name : 'Gocha user';
    }

    public function avatarUrl(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        return Storage::disk('public')->url($this->avatar_path);
    }

    public function toAuthPayload(): array
    {
        $activeListing = $this->relationLoaded('activeBusinessListing')
            ? $this->activeBusinessListing
            : $this->activeBusinessListing()->first();

        return [
            'id' => $this->id,
            'email' => $this->email,
            'phone' => $this->phone,
            'emailVerified' => $this->email_verified_at !== null,
            'phoneVerified' => $this->phone_verified_at !== null,
            'primaryLoginChannel' => $this->primary_login_channel,
            'displayName' => $this->publicDisplayName(),
            'username' => $this->username,
            'chatDisplayName' => $this->chatDisplayName(),
            'status' => $this->status,
            'bio' => $this->bio,
            'language' => $this->language ?: 'en',
            'avatarUrl' => $this->avatarUrl(),
            'discoverable' => $this->discoverable,
            'needsOnboarding' => $this->needsOnboarding(),
            'isAdmin' => $this->is_admin,
            'userVerificationStatus' => $this->user_verification_status,
            'effectiveVerificationStatus' => $this->effectiveVerificationStatus(),
            'profileMode' => $this->profile_mode,
            'businessChatName' => $this->business_chat_name,
            'businessChatWebsite' => $this->business_chat_website,
            'activeBusinessListingId' => $this->active_business_listing_id,
            'activeBusinessListing' => $activeListing?->toSummaryPayload(),
            'termsAccepted' => $this->terms_accepted_at !== null,
            'aiFeaturesEnabled' => (bool) $this->ai_features_enabled,
            'aiConsentDecided' => $this->ai_consent_decided_at !== null,
            'aiConsent' => app(AiConsent::class)->statusPayload($this),
        ];
    }

    public function toPublicProfilePayload(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'displayName' => $this->publicDisplayName(),
            'status' => $this->status,
            'bio' => $this->bio,
            'avatarUrl' => $this->avatarUrl(),
            'verificationStatus' => $this->effectiveVerificationStatus(),
            'profileMode' => $this->profile_mode,
            'website' => $this->isBusinessProfileMode() ? $this->business_chat_website : null,
            'chatUserId' => $this->id,
        ];
    }

    public function toAccountSwitcherPayload(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->loginLabel(),
            'displayName' => $this->publicDisplayName(),
            'avatarUrl' => $this->avatarUrl(),
            'primaryLoginChannel' => $this->primary_login_channel,
        ];
    }
}
