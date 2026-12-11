<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\OtpVerificationException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AccountIdentifierService;
use App\Services\Auth\AccountLinkService;
use App\Services\Auth\DeviceTokenService;
use App\Services\Auth\OtpAuthService;
use App\Services\Push\PushTokenRegistry;
use App\Support\AccountChannel;
use App\Support\AppLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthOtpController extends Controller
{
    public function __construct(
        private readonly OtpAuthService $otpAuth,
        private readonly DeviceTokenService $deviceTokens,
        private readonly AccountIdentifierService $identifiers,
        private readonly AccountLinkService $accountLinks,
        private readonly PushTokenRegistry $pushTokens,
    ) {}

    public function request(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['sometimes', 'string', Rule::in(AccountChannel::all())],
            'identifier' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email:rfc', 'max:255'],
            'mode' => ['required', 'string', 'in:signin,signup,link'],
            'recaptchaToken' => ['sometimes', 'nullable', 'string', 'max:8000'],
        ]);

        try {
            [$channel, $identifier] = $this->resolveChannelIdentifier($validated);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'identifier' => [$e->getMessage()],
            ]);
        }
        $actor = $validated['mode'] === 'link' ? $this->requireActor($request) : $this->optionalActor($request);

        $payload = $this->otpAuth->requestCode(
            $channel,
            $identifier,
            $validated['mode'],
            $validated['recaptchaToken'] ?? null,
            $actor,
        );

        return response()->json($payload);
    }

    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['sometimes', 'string', Rule::in(AccountChannel::all())],
            'identifier' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email:rfc', 'max:255'],
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
            'mode' => ['required', 'string', 'in:signin,signup,link'],
            'firebaseIdToken' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
            'country' => ['sometimes', 'nullable', 'string', 'max:8'],
            'linkCurrentAccount' => ['sometimes', 'boolean'],
        ]);

        try {
            [$channel, $identifier] = $this->resolveChannelIdentifier($validated);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'identifier' => [$e->getMessage()],
            ]);
        }
        $actor = $validated['mode'] === 'link' ? $this->requireActor($request) : $this->optionalActor($request);

        try {
            $user = $this->otpAuth->verifyCode(
                $channel,
                $identifier,
                $validated['code'],
                $validated['mode'],
                $actor,
                $validated['firebaseIdToken'] ?? null,
                [
                    'language' => $validated['language'] ?? null,
                    'country' => $validated['country'] ?? null,
                    'ipCountry' => $this->requestCountry($request),
                ],
            );
        } catch (OtpVerificationException $e) {
            throw $e;
        }

        if ($validated['mode'] === 'link') {
            return response()->json([
                'user' => $user->load('activeBusinessListing')->toAuthPayload(),
            ]);
        }

        $this->linkCurrentAccountIfRequested(
            (bool) ($validated['linkCurrentAccount'] ?? false),
            $actor,
            $user,
        );

        Auth::login($user);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $deviceToken = $this->deviceTokens->issue($user, $request);

        return response()->json([
            'user' => $user->load('activeBusinessListing')->toAuthPayload(),
            'deviceToken' => $deviceToken->plainTextToken,
            'account' => $user->toAccountSwitcherPayload(),
        ]);
    }

    /**
     * Switches the authenticated session to the owner of a stored device
     * token. The token is the proof that this device may act as the target
     * account: being linked is not enough (docs/design/auth-tokens.md).
     * Device-token switches also persist a two-way account link so the pair
     * shows up in the account list on every device.
     */
    public function switchSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'deviceToken' => ['sometimes', 'nullable', 'string', 'max:512'],
            'userId' => ['sometimes', 'nullable', 'integer'],
        ]);

        // A disabled user (3-17) is no actor: nothing is linked to them.
        $actor = $this->optionalActor($request);

        $presentedDeviceToken = $validated['deviceToken'] ?? null;
        $hasPresentedToken = is_string($presentedDeviceToken) && $presentedDeviceToken !== '';
        $requestedUserId = isset($validated['userId']) ? (int) $validated['userId'] : null;
        $requireProof = (bool) config('gocha.auth.switch_requires_device_token', true);

        if (! $hasPresentedToken && ! $requestedUserId) {
            throw ValidationException::withMessages([
                'userId' => ['Provide a device token for the account to switch to.'],
            ]);
        }

        $target = null;
        $provenToken = null;

        if ($hasPresentedToken) {
            $candidate = $this->deviceTokens->findValid($presentedDeviceToken);
            // A token for a different account than the one asked for proves nothing.
            if ($candidate && (! $requestedUserId || $requestedUserId === $candidate->tokenable->id)) {
                $provenToken = $candidate;
                $target = $candidate->tokenable;
                $this->deviceTokens->recordUse($candidate);

                if ($actor && $actor->id !== $target->id) {
                    $this->accountLinks->link($actor, $target);
                }
            }
        }

        if (! $target && $requestedUserId && $actor) {
            $linked = $requestedUserId !== $actor->id
                && $this->accountLinks->areLinked($actor->id, $requestedUserId);

            // The caller is already authenticated as this account, or the
            // owner turned the link-only switch back on.
            if ($requestedUserId === $actor->id || ($linked && ! $requireProof)) {
                $target = User::query()->find($requestedUserId);
                if (! $target) {
                    return response()->json([
                        'code' => 'ACCOUNT_NOT_FOUND',
                        'message' => 'That account no longer exists.',
                    ], 404);
                }
            } elseif ($linked && ! $hasPresentedToken) {
                return response()->json([
                    'code' => 'DEVICE_TOKEN_REQUIRED',
                    'message' => 'Sign in to this account on this device to switch to it.',
                ], 403);
            }
        }

        if (! $target) {
            if ($hasPresentedToken) {
                return response()->json([
                    'code' => 'INVALID_DEVICE_TOKEN',
                    'message' => 'This account needs to sign in again.',
                ], 401);
            }

            if (! $actor) {
                return response()->json([
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Sign in required.',
                ], 401);
            }

            return response()->json([
                'code' => 'ACCOUNT_NOT_LINKED',
                'message' => 'Those accounts are not linked.',
            ], 403);
        }

        if ($target->isDisabled()) {
            return response()->json([
                'code' => 'ACCOUNT_DISABLED',
                'message' => OtpAuthService::DISABLED_MESSAGE,
            ], 403);
        }

        Auth::guard('web')->login($target);

        // Token clients keep the presented token until the new one is first
        // used, so a lost response cannot strand the account. Cookie sessions
        // never authenticate with the bearer, so there it is revoked at once.
        $stateful = $request->hasSession();
        if ($stateful) {
            $request->session()->regenerate();
        }

        $replaces = $stateful ? null : $provenToken;
        $deviceToken = $this->deviceTokens->issue($target, $request, $replaces);

        if ($hasPresentedToken && ! $replaces) {
            $this->deviceTokens->revokeCurrent($presentedDeviceToken);
        }

        return response()->json([
            'user' => $target->load('activeBusinessListing')->toAuthPayload(),
            'deviceToken' => $deviceToken->plainTextToken,
            'account' => $target->toAccountSwitcherPayload(),
        ]);
    }

    public function issueDeviceToken(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Sign in required.');
        }

        $deviceToken = $this->deviceTokens->issue($user, $request);

        return response()->json([
            'deviceToken' => $deviceToken->plainTextToken,
            'account' => $user->toAccountSwitcherPayload(),
        ]);
    }

    /**
     * POST is the supported method. GET stays for shipped builds; a browser
     * request from another site is ignored so a link or redirect cannot sign
     * anyone out. Native clients do not send Sec-Fetch-Site.
     */
    public function clearSession(Request $request): JsonResponse
    {
        if ($request->isMethod('GET')) {
            $fetchSite = strtolower((string) $request->headers->get('Sec-Fetch-Site', ''));
            if ($fetchSite !== '' && ! in_array($fetchSite, ['same-origin', 'none'], true)) {
                return response()->json([
                    'code' => 'FORBIDDEN',
                    'message' => 'Use POST to clear the session.',
                ], 403);
            }
        }

        // The account leaving this device stops getting pushes on it (docs/design/push.md).
        $this->pushTokens->forgetOnSignOut($request);
        $this->deviceTokens->revokeCurrent($request->bearerToken());
        $this->invalidateWebSession($request);

        return response()->json([
            'message' => 'Session cleared.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        // The account leaving this device stops getting pushes on it (docs/design/push.md).
        $this->pushTokens->forgetOnSignOut($request);
        $this->deviceTokens->revokeCurrent($request->bearerToken());

        if (! $request->boolean('device_only')) {
            $this->invalidateWebSession($request);
        }

        return response()->json([
            'message' => 'Signed out.',
        ]);
    }

    private function invalidateWebSession(Request $request): void
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $path = config('session.path', '/');
        $names = array_filter([
            config('session.cookie'),
            Auth::guard('web')->getRecallerName(),
            'XSRF-TOKEN',
        ]);
        $domains = array_unique([
            null,
            config('session.domain'),
            'app.gocha.ai',
            '.app.gocha.ai',
        ], SORT_REGULAR);

        foreach ($names as $name) {
            foreach ($domains as $domain) {
                Cookie::queue(Cookie::forget((string) $name, $path, $domain));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: string, 1: string}
     */
    private function resolveChannelIdentifier(array $validated): array
    {
        if (isset($validated['channel'], $validated['identifier'])) {
            return [
                $validated['channel'],
                $this->identifiers->normalize($validated['channel'], $validated['identifier']),
            ];
        }

        if (isset($validated['email'])) {
            $legacy = $this->identifiers->channelFromLegacyEmail($validated['email']);

            return [$legacy['channel'], $legacy['identifier']];
        }

        throw ValidationException::withMessages([
            'identifier' => ['Provide channel and identifier, or email.'],
        ]);
    }

    private function linkCurrentAccountIfRequested(bool $requested, ?User $actor, User $verified): void
    {
        if (! $requested) {
            return;
        }

        if (! $actor) {
            throw new \Illuminate\Auth\AuthenticationException(
                'Sign in to your current account before linking another.',
            );
        }

        if ($actor->id !== $verified->id) {
            $this->accountLinks->link($actor, $verified);
        } else {
            throw new OtpVerificationException(
                'ACCOUNT_ALREADY_SIGNED_IN',
                filled($actor->email)
                    ? 'This account is already logged in with email.'
                    : 'This account is already logged in with phone.',
            );
        }
    }

    private function requireActor(Request $request): User
    {
        $actor = $this->optionalActor($request);
        if (! $actor) {
            abort(401, 'Sign in required.');
        }

        return $actor;
    }

    /**
     * The account already signed in on this device, from its web session or
     * its device token. A disabled user (3-17) is no actor: their session may
     * still sit in a session file on these public routes, but nothing may be
     * linked to them or rewrite their email or phone.
     */
    private function optionalActor(Request $request): ?User
    {
        $user = $request->user();
        if ($user instanceof User && ! $user->isDisabled()) {
            return $user;
        }

        // findValid already refuses a disabled user's device token; checked again here.
        $resolved = $this->deviceTokens->resolveUser($request->bearerToken());

        return $resolved instanceof User && ! $resolved->isDisabled() ? $resolved : null;
    }

    private function requestCountry(Request $request): ?string
    {
        return AppLanguage::countryFromRequestHeaders(
            $request->headers->get('CF-IPCountry'),
            $request->headers->get('CloudFront-Viewer-Country'),
            $request->headers->get('X-AppEngine-Country'),
            $request->headers->get('X-Country-Code'),
        );
    }
}
