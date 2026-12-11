<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * Get the path the user should be redirected to when they are not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return null;
        }

        return null;
    }

    /**
     * A user an admin disabled (3-17) is signed out on their next request,
     * whatever still authenticates them: their tokens are already gone, but an
     * app web session (the `web` guard behind Sanctum) lives in a session file
     * until it is used. Answers 401 like any signed-out request.
     */
    protected function authenticate($request, array $guards)
    {
        parent::authenticate($request, $guards);

        $user = $this->auth->user();
        if ($user instanceof User && $user->isDisabled()) {
            $web = $this->auth->guard('web');
            if ($web->check() && $request->hasSession()) {
                $web->logout();
                $request->session()->invalidate();
            }

            throw new AuthenticationException('Unauthenticated.', $guards);
        }
    }
}
