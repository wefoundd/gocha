<?php

namespace App\Http\Middleware\Admin;

use App\Admin\AdminSessionManager;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Session\Middleware\StartSession;

/**
 * Starts the admin session instead of the app's: own store, own cookie
 * (App\Admin\AdminSessionManager).
 *
 * For the length of an admin request the container's `session` and
 * `session.store` are the admin ones. So `@csrf`, `session()`, `old()`,
 * `back()`, `withErrors()` and validation redirects all use the admin
 * session, and no admin page can touch the app's session by accident.
 * The previous bindings come back afterwards (matters for tests and for any
 * long-running worker; under php-fpm each request starts clean anyway).
 */
class StartAdminSession extends StartSession
{
    public function __construct(AdminSessionManager $manager, private readonly Application $app)
    {
        parent::__construct($manager);
    }

    public function handle($request, Closure $next)
    {
        $previousManager = $this->app->resolved('session') ? $this->app->make('session') : null;
        $previousStore = $this->app->resolved('session.store') ? $this->app->make('session.store') : null;

        $this->app->instance('session', $this->manager);
        $this->app->instance('session.store', $this->manager->driver());
        $this->pointRedirectorAt($this->manager->driver());

        try {
            return parent::handle($request, $next);
        } finally {
            $this->restore('session', $previousManager);
            $this->restore('session.store', $previousStore);
            $this->pointRedirectorAt($this->app->make('session.store'));
        }
    }

    /** Never clean up storage that also holds the app's sessions (AdminSessionManager::ownsStorage). */
    protected function collectGarbage(Session $session)
    {
        if ($this->manager instanceof AdminSessionManager && $this->manager->ownsStorage()) {
            parent::collectGarbage($session);
        }
    }

    private function restore(string $abstract, ?object $previous): void
    {
        if ($previous !== null) {
            $this->app->instance($abstract, $previous);
        } else {
            $this->app->forgetInstance($abstract);
        }
    }

    private function pointRedirectorAt(object $store): void
    {
        if ($this->app->resolved('redirect')) {
            $this->app->make('redirect')->setSession($store);
        }
    }
}
