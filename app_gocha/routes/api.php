<?php

use App\Services\Auth\FirebasePhoneAuthService;
use App\Http\Controllers\Api\AccountDeletionController;
use App\Http\Controllers\Api\SafetyController;
use App\Http\Controllers\Api\AccountLinkController;
use App\Http\Controllers\Api\AccountSettingsController;
use App\Http\Controllers\Api\Admin\AdminBusinessListingController;
use App\Http\Controllers\Api\Admin\AdminVerificationController;
use App\Http\Controllers\Api\AuthOtpController;
use App\Http\Controllers\Api\AuthReviewLoginController;
use App\Http\Controllers\Api\AuthTokenController;
use App\Services\Auth\ReviewLoginService;
use App\Http\Controllers\Api\BusinessListingController;
use App\Http\Controllers\Api\BusinessDraftController;
use App\Http\Controllers\Api\BusinessPhotoController;
use App\Http\Controllers\Api\BusinessWebsiteReadController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderPaymentController;
use App\Http\Controllers\Api\PaymentAccountController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Services\Payments\Payments;
use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\CallWebhookController;
use App\Http\Controllers\Api\CatchUpController;
use App\Http\Controllers\Api\CatchUpDismissalController;
use App\Http\Controllers\Api\AiRetrievalController;
use App\Http\Controllers\Api\GochaAiController;
use App\Http\Controllers\Api\CommunityGroupController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\ConversationPreferenceController;
use App\Http\Controllers\Api\GlobalSearchController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\ProfileCardController;
use App\Http\Controllers\Api\PlacesController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\VersionController;
use App\Services\Business\Extraction\BusinessDraftService;
use App\Services\Calls\CallService;
use App\Services\WebsiteReader\BusinessWebsiteReadService;
use App\Support\AppLanguage;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'show']);
Route::get('/version', [VersionController::class, 'show']);

Route::get('/meta', function (FirebasePhoneAuthService $firebasePhone, ReviewLoginService $reviewLogin) {
    $phoneEnabled = $firebasePhone->isConfigured();

    return response()->json([
        'service' => 'gocha-api',
        'message' => 'Mobile-first API. Web shell is served at the site root.',
        'apiHealth' => url('/api/health'),
        'apiVersion' => url('/api/version'),
        'plannedHostname' => config('gocha.planned_hostname'),
        'auth' => [
            'otpRequest' => url('/api/auth/otp/request'),
            'otpVerify' => url('/api/auth/otp/verify'),
            'reviewLogin' => url('/api/auth/review/login'),
            'me' => url('/api/me'),
            'channels' => ['email', 'phone'],
            'phoneSignInEnabled' => $phoneEnabled,
            'reviewLoginEnabled' => $reviewLogin->isEnabled(),
            'reviewLoginEmail' => $reviewLogin->isEnabled() ? $reviewLogin->configuredEmail() : null,
            'firebase' => $phoneEnabled ? $firebasePhone->publicConfig() : null,
        ],
        'account' => [
            'channels' => ['email', 'phone'],
            'phoneSignInEnabled' => $phoneEnabled,
            'multiAccount' => true,
        ],
        // Null: realtime is off and the apps poll. Only published when events are really
        // sent to Reverb, a key exists and the public socket host is set. The key is public.
        'realtime' => config('broadcasting.default') === 'reverb'
            && config('broadcasting.connections.reverb.key')
            && config('gocha.realtime.client_host')
            ? [
                'key' => (string) config('broadcasting.connections.reverb.key'),
                'host' => (string) config('gocha.realtime.client_host'),
                'port' => (int) config('gocha.realtime.client_port'),
                'scheme' => config('gocha.realtime.client_scheme') === 'http' ? 'http' : 'https',
                'path' => (string) config('gocha.realtime.client_path'),
            ]
            : null,
        // False: the apps hide the call buttons and the call endpoints answer 404.
        'calls' => ['enabled' => CallService::enabled()],
        // The one payments switch (3-11 card button, 3-14 endpoints): false = the Pay button
        // stays disabled and the payment and onboarding endpoints answer 404.
        'payments' => ['enabled' => Payments::enabled()],
        // 3-06: the "Set up with AI" path for business owners. `extraction` false
        // hides it (the manual form stays); `websiteReader` false hides the
        // website step (menu files only). Both false while a switch is off or
        // the queue would run the job inside the request.
        'businessAi' => [
            'extraction' => app(BusinessDraftService::class)->canQueue(),
            'websiteReader' => app(BusinessWebsiteReadService::class)->canQueue(),
            // 4-10: false hides the owner's "Automated replies" switch (the assistant is off
            // for everyone, or the queue would run it inside a request).
            'assistant' => app(\App\Services\Business\Assistant\BusinessAssistant::class)->canQueue(),
        ],
        'languages' => AppLanguage::options(),
        'defaultLanguage' => AppLanguage::DEFAULT,
    ] + (\App\Services\GochaAi\FindIt\FindIt::enabled()
        // 4-08: "Find it" in search and Gocha AI chat, only while it is on, so the off
        // response is exactly the shipped one (the app reads a missing key as off). The
        // person also needs the retrieval consent (aiConsent.version 2 in /api/me).
        ? ['findIt' => ['enabled' => true]]
        : []));
});

Route::get('/groups/discover', [CommunityGroupController::class, 'discover']);
Route::get('/groups/search', [CommunityGroupController::class, 'search']);
Route::get('/businesses', [BusinessListingController::class, 'index']);
Route::get('/businesses/industries', [BusinessListingController::class, 'industries']);
Route::get('/businesses/mine', [BusinessListingController::class, 'mine'])
    ->middleware('auth:sanctum');
Route::get('/businesses/{slug}', [BusinessListingController::class, 'show']);
// Catalog (3-09): available items of an approved business; {business} is the slug or id.
Route::get('/businesses/{business}/catalog', [CatalogController::class, 'showPublic']);
Route::get('/c/{slug}', [ProfileCardController::class, 'showPublic'])
    ->where('slug', '[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*');

// Private media (1A-16). The signed URL is the permission; see MediaController.
// A chat screen loads many files at once, so these skip the per-IP api limit.
Route::prefix('media')
    ->withoutMiddleware([ThrottleRequests::class.':api'])
    ->middleware(['signed:relative', 'throttle:media'])
    ->group(function () {
        Route::get('/verification/{verificationSubmission}', [MediaController::class, 'verification'])
            ->name('media.verification');
        Route::get('/{path}', [MediaController::class, 'chat'])
            ->where('path', '.+')
            ->name('media.chat');
    });

Route::prefix('auth/otp')
    ->withoutMiddleware([ThrottleRequests::class.':api'])
    ->group(function () {
    Route::post('/request', [AuthOtpController::class, 'request'])
        ->middleware('throttle:otp-request');
    Route::post('/verify', [AuthOtpController::class, 'verify'])
        ->middleware('throttle:otp-verify');
});

Route::post('/auth/review/login', [AuthReviewLoginController::class, 'login'])
    ->middleware('throttle:review-login');

Route::post('/auth/switch', [AuthOtpController::class, 'switchSession'])
    ->middleware('throttle:30,1');

// POST is the supported method; GET stays for shipped builds.
Route::match(['get', 'post'], '/auth/clear-session', [AuthOtpController::class, 'clearSession']);
Route::post('/auth/logout', [AuthOtpController::class, 'logout']);

// Stripe (3-14, docs/design/payments-stripe.md). No session: Stripe's signature
// over the raw body is the credential, one secret per endpoint. Outside the
// shared `api` limit (Stripe sends bursts) and not behind the payments switch.
Route::withoutMiddleware([ThrottleRequests::class.':api'])->group(function () {
    Route::post('/webhooks/stripe/connect', [StripeWebhookController::class, 'connect'])
        ->middleware('throttle:stripe-webhook');
    Route::post('/webhooks/stripe/platform', [StripeWebhookController::class, 'platform'])
        ->middleware('throttle:stripe-webhook');
});

// Where Stripe sends the owner's browser during hosted onboarding. No session
// there either: the link is signed by us and expires.
Route::middleware(['signed', 'throttle:20,1'])->group(function () {
    Route::get('/payments/onboarding/{businessListing}/refresh', [PaymentAccountController::class, 'onboardingRefresh'])
        ->whereNumber('businessListing')
        ->name('payments.onboarding.refresh');
    Route::get('/payments/onboarding/{businessListing}/return', [PaymentAccountController::class, 'onboardingReturn'])
        ->whereNumber('businessListing')
        ->name('payments.onboarding.return');
});

// Calls (1B-02, docs/design/calls-backend.md). These routes have their own limits
// instead of the shared `api` one, so chat traffic cannot stop someone answering
// or hanging up. All but leave and the webhook sit behind the kill switch: those
// two stay open so a call that is live when calls are switched off can still end.
Route::withoutMiddleware([ThrottleRequests::class.':api'])->group(function () {
    // No session: the provider's signature over the body is the credential.
    Route::post('/calls/webhook/{provider}', [CallWebhookController::class, 'handle'])
        ->middleware('throttle:calls-webhook');

    Route::post('/calls/{call}/leave', [CallController::class, 'leave'])
        ->middleware(['auth:sanctum', 'throttle:calls-signal']);

    Route::middleware(['calls.enabled', 'auth:sanctum'])->group(function () {
        Route::middleware('throttle:calls-read')->group(function () {
            Route::get('/conversations/{conversation}/calls/active', [CallController::class, 'active']);
            Route::get('/calls', [CallController::class, 'index']);
            Route::get('/calls/{call}', [CallController::class, 'show']);
        });

        Route::middleware('throttle:calls-signal')->group(function () {
            Route::post('/conversations/{conversation}/calls', [CallController::class, 'start'])
                ->middleware('throttle:calls-start');
            Route::post('/calls/{call}/accept', [CallController::class, 'accept']);
            Route::post('/calls/{call}/token', [CallController::class, 'token']);
            Route::post('/calls/{call}/decline', [CallController::class, 'decline']);
            Route::post('/calls/{call}/cancel', [CallController::class, 'cancel']);
        });
    });
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/accounts/linked', [AccountLinkController::class, 'index']);
    Route::post('/accounts/link', [AccountLinkController::class, 'store']);
    Route::post('/accounts/unlink', [AccountLinkController::class, 'destroy']);

    Route::get('/me', [ProfileController::class, 'me']);
    Route::get('/me/settings', [AccountSettingsController::class, 'show']);
    Route::put('/me/settings', [AccountSettingsController::class, 'update']);
    Route::put('/me/push-token', [PushTokenController::class, 'update'])
        ->middleware('throttle:10,1');
    Route::delete('/me/push-token', [PushTokenController::class, 'destroy']);
    Route::post('/account/delete', [AccountDeletionController::class, 'destroy'])
        ->middleware('throttle:5,1');
    Route::post('/profile/accept-terms', [ProfileController::class, 'acceptTerms']);
    Route::post('/profile/ai-consent', [ProfileController::class, 'updateAiConsent']);
    Route::post('/profile/ai-consent/later', [ProfileController::class, 'deferAiConsent']);
    Route::get('/blocks', [SafetyController::class, 'blocks']);
    Route::post('/blocks', [SafetyController::class, 'block']);
    Route::delete('/blocks/{user}', [SafetyController::class, 'unblock']);
    Route::post('/reports', [SafetyController::class, 'report'])
        ->middleware('throttle:20,1');
    Route::post('/profile/onboarding', [ProfileController::class, 'completeOnboarding']);
    Route::post('/profile/update', [ProfileController::class, 'updateProfile']);
    Route::post('/profile/contact', [ProfileController::class, 'updateContact']);
    Route::post('/profile/mode', [ProfileController::class, 'updateProfileMode']);
    Route::post('/profile/language', [ProfileController::class, 'updateLanguage']);
    Route::post('/profile/username', [ProfileController::class, 'updateUsername']);
    Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::get('/users/search', [ProfileController::class, 'search']);
    Route::get('/search', [GlobalSearchController::class, 'search']);
    Route::get('/places/autocomplete', [PlacesController::class, 'autocomplete']);
    Route::post('/places/details', [PlacesController::class, 'details']);

    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::get('/inbox/unread', [ConversationController::class, 'inboxUnread']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
    Route::get('/conversations/{conversation}/messages', [ConversationController::class, 'messages']);
    Route::post('/conversations/{conversation}/messages', [ConversationController::class, 'sendMessage']);
    Route::post('/conversations/{conversation}/messages/{message}/act', [ConversationController::class, 'actOnMessage']);
    Route::post('/conversations/{conversation}/messages/{message}/delete', [ConversationController::class, 'deleteMessage']);
    Route::post('/conversations/{conversation}/typing', [ConversationController::class, 'setTyping'])
        ->middleware('throttle:120,1');
    Route::get('/conversations/{conversation}/typing', [ConversationController::class, 'typing']);
    Route::post('/conversations/{conversation}/read', [ConversationController::class, 'markRead']);
    Route::put('/conversations/{conversation}/preferences', [ConversationPreferenceController::class, 'update']);
    Route::post('/conversations/{conversation}/participants', [ConversationController::class, 'addParticipant']);
    Route::delete('/conversations/{conversation}/participants/{user}', [ConversationController::class, 'removeParticipant']);
    // 4-07: suggested replies for a chat Catch Up flagged, and hiding them. 404 while
    // GOCHA_SUGGESTED_REPLIES_ENABLED is off. Reading never sends a message.
    Route::get('/conversations/{conversation}/suggested-replies', [\App\Http\Controllers\Api\SuggestedReplyController::class, 'show'])
        ->middleware('throttle:suggested-replies');
    Route::delete('/conversations/{conversation}/suggested-replies', [\App\Http\Controllers\Api\SuggestedReplyController::class, 'destroy'])
        ->middleware('throttle:suggested-replies');
    Route::get('/statuses', [StatusController::class, 'index']);
    Route::post('/statuses', [StatusController::class, 'store']);
    Route::post('/statuses/media', [StatusController::class, 'storeMedia']);
    Route::get('/statuses/users/{user}', [StatusController::class, 'showUser']);
    Route::post('/statuses/{statusItem}/view', [StatusController::class, 'view']);
    Route::get('/statuses/{statusItem}/viewers', [StatusController::class, 'viewers']);
    Route::patch('/statuses/{statusItem}', [StatusController::class, 'update']);
    Route::post('/statuses/{statusItem}', [StatusController::class, 'update']);
    Route::delete('/statuses/{statusItem}', [StatusController::class, 'destroy']);
    Route::get('/catch-up', [CatchUpController::class, 'show']);
    // 4-06: dismiss a Catch Up item and undo. 404 while GOCHA_ATTENTION_ENABLED is off.
    Route::post('/catch-up/dismissals', [CatchUpDismissalController::class, 'store'])
        ->middleware('throttle:catch-up-dismiss');
    Route::delete('/catch-up/dismissals/{messageId}/{signal}', [CatchUpDismissalController::class, 'destroy'])
        ->middleware('throttle:catch-up-dismiss');
    Route::post('/gocha-ai/chat', [GochaAiController::class, 'chat'])
        ->middleware('throttle:30,1');
    // Retrieval (4-03): internal for 4-08, 404 while GOCHA_AI_RETRIEVAL_ENABLED is off.
    Route::post('/ai/retrieval/search', [AiRetrievalController::class, 'search'])
        ->middleware('throttle:20,1');
    // 4-08 "Find it" section of search: 404 while GOCHA_AI_FIND_IT_ENABLED (or the pipeline or retrieval) is off.
    Route::post('/ai/find', [\App\Http\Controllers\Api\FindItController::class, 'search'])
        ->middleware('throttle:20,1');

    Route::get('/profile-cards', [ProfileCardController::class, 'index']);
    Route::post('/profile-cards', [ProfileCardController::class, 'store']);
    Route::get('/profile-cards/requests', [ProfileCardController::class, 'incomingRequests']);
    Route::post('/profile-cards/accesses/{profileCardAccess}/approve', [ProfileCardController::class, 'approve']);
    Route::post('/profile-cards/accesses/{profileCardAccess}/decline', [ProfileCardController::class, 'decline']);
    Route::get('/profile-cards/{profileCard}', [ProfileCardController::class, 'show']);
    Route::put('/profile-cards/{profileCard}', [ProfileCardController::class, 'update']);
    Route::delete('/profile-cards/{profileCard}', [ProfileCardController::class, 'destroy']);
    Route::post('/profile-cards/{profileCard}/photo', [ProfileCardController::class, 'uploadPhoto']);
    Route::post('/profile-cards/{profileCard}/request', [ProfileCardController::class, 'requestAccess']);
    Route::post('/profile-cards/{profileCard}/grant', [ProfileCardController::class, 'grant']);
    Route::get('/users/{user}/profile-cards', [ProfileCardController::class, 'listedForUser']);

    Route::post('/auth/device-token', [AuthOtpController::class, 'issueDeviceToken'])
        ->middleware('throttle:device-token-issue');
    Route::post('/auth/token/rotate', [AuthTokenController::class, 'rotate'])
        ->middleware('throttle:token-rotate');

    Route::post('/businesses/import-google', [BusinessListingController::class, 'importGoogle']);
    Route::post('/businesses', [BusinessListingController::class, 'store']);
    Route::put('/businesses/mine/{businessListing}', [BusinessListingController::class, 'update']);
    Route::post('/businesses/mine/{businessListing}/draft', [BusinessListingController::class, 'saveDraft']);
    Route::post('/businesses/mine/{businessListing}/submit', [BusinessListingController::class, 'submit']);
    Route::post('/businesses/mine/{businessListing}/unpublish', [BusinessListingController::class, 'unpublish']);
    Route::post('/businesses/mine/{businessListing}/cover', [BusinessListingController::class, 'uploadCover']);
    Route::post('/businesses/mine/{businessListing}/logo', [BusinessListingController::class, 'uploadLogo']);
    Route::post('/businesses/mine/{businessListing}/sync-reviews', [BusinessListingController::class, 'syncReviews']);
    Route::post('/businesses/mine/{businessListing}/chat', [BusinessListingController::class, 'setChat']);
    // 4-10: the owner turns the automated business assistant on or off (default off).
    Route::post('/businesses/mine/{businessListing}/assistant', [BusinessListingController::class, 'setAssistant'])
        ->middleware('throttle:30,1');
    Route::delete('/businesses/mine/{businessListing}', [BusinessListingController::class, 'destroy']);
    // Safe website reader (3-04). Owner only; per-business and per-user limits are in the service.
    Route::post('/businesses/mine/{businessListing}/website-read', [BusinessWebsiteReadController::class, 'store']);
    Route::get('/businesses/mine/{businessListing}/website-read', [BusinessWebsiteReadController::class, 'latest']);
    Route::get('/businesses/mine/{businessListing}/website-read/{websiteRead}', [BusinessWebsiteReadController::class, 'show']);
    // AI business draft (3-05, docs/design/business-extraction.md). Owner only
    // (BusinessListingPolicy::manageDraft); run limits are in BusinessDraftService.
    Route::prefix('/businesses/mine/{businessListing}/ai-draft')->whereNumber('businessListing')->group(function () {
        Route::get('/uploads', [BusinessDraftController::class, 'uploads']);
        Route::post('/uploads', [BusinessDraftController::class, 'storeUpload'])->middleware('throttle:20,1');
        Route::delete('/uploads/{businessDraftUpload}', [BusinessDraftController::class, 'destroyUpload'])->whereNumber('businessDraftUpload');
        Route::post('/', [BusinessDraftController::class, 'store']);
        Route::get('/', [BusinessDraftController::class, 'latest']);
        Route::get('/{businessDraft}', [BusinessDraftController::class, 'show'])->whereNumber('businessDraft');
        // 3-06: the owner approves the draft in one call (one-shot: the draft is deleted on success).
        Route::post('/{businessDraft}/apply', [BusinessDraftController::class, 'apply'])
            ->whereNumber('businessDraft')
            ->middleware('throttle:20,1');
    });
    // Chat with a business (3-02). New threads have their own hourly/daily cap in BusinessChatService.
    Route::post('/businesses/{businessListing}/conversation', [ConversationController::class, 'startBusiness'])
        ->whereNumber('businessListing')
        ->middleware('throttle:30,1');

    // Catalog (3-09, docs/design/catalog.md): owner only (BusinessListingPolicy::manageCatalog).
    Route::prefix('/businesses/mine/{businessListing}/catalog')->whereNumber('businessListing')->group(function () {
        Route::get('/', [CatalogController::class, 'index']);
        Route::post('/', [CatalogController::class, 'store']);
        Route::post('/reorder', [CatalogController::class, 'reorder']);
        Route::put('/{catalogItem}', [CatalogController::class, 'update'])->whereNumber('catalogItem');
        Route::post('/{catalogItem}/availability', [CatalogController::class, 'availability'])->whereNumber('catalogItem');
        Route::post('/{catalogItem}/photo', [CatalogController::class, 'uploadPhoto'])->whereNumber('catalogItem');
        Route::delete('/{catalogItem}/photo', [CatalogController::class, 'removePhoto'])->whereNumber('catalogItem');
        Route::delete('/{catalogItem}', [CatalogController::class, 'destroy'])->whereNumber('catalogItem');
    });

    // Business photos (3-07, docs/design/business-photos.md): owner only (BusinessListingPolicy::managePhotos).
    // Changes share the `business-photos` limiter; website imports also have hourly limits in the service.
    Route::prefix('/businesses/mine/{businessListing}/photos')->whereNumber('businessListing')->group(function () {
        Route::get('/', [BusinessPhotoController::class, 'index']);
        Route::get('/website-candidates', [BusinessPhotoController::class, 'candidates']);
        Route::middleware('throttle:business-photos')->group(function () {
            Route::post('/', [BusinessPhotoController::class, 'store']);
            Route::post('/import', [BusinessPhotoController::class, 'import']);
            Route::post('/reorder', [BusinessPhotoController::class, 'reorder']);
            Route::post('/{businessPhoto}/cover', [BusinessPhotoController::class, 'cover'])->whereNumber('businessPhoto');
            Route::delete('/{businessPhoto}', [BusinessPhotoController::class, 'destroy'])->whereNumber('businessPhoto');
        });
    });

    // Orders and reservations (3-10, docs/design/orders.md). No route marks an
    // order paid, refunded or expired: that is the payment webhook (3-14) and
    // the expiry job.
    Route::middleware('throttle:orders-create')->group(function () {
        Route::post('/businesses/{businessListing}/orders', [OrderController::class, 'store'])->whereNumber('businessListing');
        Route::post('/businesses/{businessListing}/reservations', [ReservationController::class, 'store'])->whereNumber('businessListing');
    });
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show'])->whereNumber('order');
    Route::post('/orders/{order}/submit', [OrderController::class, 'submit'])->whereNumber('order');
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order');
    // 3-14: what the payment sheet needs. Never marks the order paid.
    Route::post('/orders/{order}/payment', [OrderPaymentController::class, 'start'])->whereNumber('order')
        ->middleware('throttle:payments-start');
    Route::get('/reservations', [ReservationController::class, 'index']);
    Route::get('/reservations/{reservation}', [ReservationController::class, 'show'])->whereNumber('reservation');
    Route::post('/reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])->whereNumber('reservation');

    // Business side: owner only (BusinessListingPolicy::manageOrders).
    Route::prefix('/businesses/mine/{businessListing}')->whereNumber('businessListing')->group(function () {
        Route::get('/orders', [OrderController::class, 'businessIndex']);
        Route::get('/orders/{order}', [OrderController::class, 'businessShow'])->whereNumber('order');
        Route::post('/orders/{order}/transition', [OrderController::class, 'businessTransition'])->whereNumber('order');
        Route::post('/orders/{order}/refunds', [OrderPaymentController::class, 'refund'])->whereNumber('order')
            ->middleware('throttle:20,1');
        Route::get('/reservations', [ReservationController::class, 'businessIndex']);
        Route::get('/reservations/{reservation}', [ReservationController::class, 'businessShow'])->whereNumber('reservation');
        Route::post('/reservations/{reservation}/transition', [ReservationController::class, 'businessTransition'])->whereNumber('reservation');

        // The business's Stripe account (3-14). 404 while payments are off.
        Route::get('/payments', [PaymentAccountController::class, 'show']);
        Route::get('/payments/payouts', [PaymentAccountController::class, 'payouts']);
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('/payments/account', [PaymentAccountController::class, 'store']);
            Route::post('/payments/onboarding-link', [PaymentAccountController::class, 'onboardingLink']);
        });
    });

    Route::get('/groups/mine', [CommunityGroupController::class, 'mine']);
    Route::post('/groups', [CommunityGroupController::class, 'store']);
    Route::put('/groups/{communityGroup}', [CommunityGroupController::class, 'update']);
    Route::post('/groups/{communityGroup}/join-requests', [CommunityGroupController::class, 'requestJoin']);
    Route::get('/groups/{communityGroup}/join-requests', [CommunityGroupController::class, 'joinRequests']);
    Route::post('/groups/{communityGroup}/join-requests/{membership}/approve', [CommunityGroupController::class, 'approveJoin']);
    Route::post('/groups/{communityGroup}/join-requests/{membership}/decline', [CommunityGroupController::class, 'declineJoin']);

    Route::get('/verifications/mine', [VerificationController::class, 'mine']);
    Route::post('/verifications/user', [VerificationController::class, 'submitUserIdentity']);
    Route::post('/verifications/business/{businessListing}', [VerificationController::class, 'submitBusinessListing']);

    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('/reports', [SafetyController::class, 'adminReports']);
        Route::post('/reports/{contentReport}/resolve', [SafetyController::class, 'resolveReport']);
        Route::get('/business-listings', [AdminBusinessListingController::class, 'index']);
        Route::post('/business-listings/{businessListing}/approve', [AdminBusinessListingController::class, 'approve']);
        Route::post('/business-listings/{businessListing}/reject', [AdminBusinessListingController::class, 'reject']);

        // No fee route here (3-17 review): the fee changes only in the web admin
        // (/admin/fees, 2FA and an audit row). The app never read or set it.

        Route::get('/verifications', [AdminVerificationController::class, 'index']);
        Route::post('/verifications/{verificationSubmission}/approve', [AdminVerificationController::class, 'approve']);
        Route::post('/verifications/{verificationSubmission}/reject', [AdminVerificationController::class, 'reject']);
    });
});
