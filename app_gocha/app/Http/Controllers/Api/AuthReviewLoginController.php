<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AccountLinkService;
use App\Services\Auth\DeviceTokenService;
use App\Services\Auth\OtpAuthService;
use App\Services\Auth\ReviewLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthReviewLoginController extends Controller
{
    public function __construct(
        private readonly ReviewLoginService $reviewLogin,
        private readonly DeviceTokenService $deviceTokens,
        private readonly AccountLinkService $accountLinks,
    ) {}

    public function login(Request $request): JsonResponse
    {
        if (! $this->reviewLogin->isEnabled()) {
            return response()->json([
                'code' => 'REVIEW_LOGIN_DISABLED',
                'message' => 'Password sign-in is not available.',
            ], 404);
        }

        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'linkCurrentAccount' => ['sometimes', 'boolean'],
        ]);

        $user = $this->reviewLogin->attempt($validated['email'], $validated['password']);
        if (! $user) {
            return response()->json([
                'code' => 'INVALID_CREDENTIALS',
                'message' => 'That email or password is incorrect.',
            ], 401);
        }

        if ($user->isDisabled()) {
            return response()->json([
                'code' => 'ACCOUNT_DISABLED',
                'message' => OtpAuthService::DISABLED_MESSAGE,
            ], 403);
        }

        if ($validated['linkCurrentAccount'] ?? false) {
            // A disabled user (3-17) is no actor: nothing is linked to them.
            $actor = $request->user();
            if (! $actor instanceof User || $actor->isDisabled()) {
                $resolved = $this->deviceTokens->resolveUser($request->bearerToken());
                $actor = $resolved instanceof User && ! $resolved->isDisabled() ? $resolved : null;
            }
            if (! $actor) {
                return response()->json([
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Sign in to your current account before linking another.',
                ], 401);
            }
            if ($actor->id !== $user->id) {
                $this->accountLinks->link($actor, $user);
            } else {
                return response()->json([
                    'code' => 'ACCOUNT_ALREADY_SIGNED_IN',
                    'message' => filled($actor->email)
                        ? 'This account is already logged in with email.'
                        : 'This account is already logged in with phone.',
                ], 422);
            }
        }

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
}
