<?php

namespace App\Admin;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Session\SessionManager;

/**
 * A second session store, only for /admin.
 *
 * It uses the same driver as the app's session (file, redis, ...) but its own
 * cookie (name, path /admin, SameSite=strict, Secure, short lifetime) and,
 * for the file driver, its own folder. The
 * app's Sanctum session and the `web` guard never see it, and an admin request
 * never reads or writes the app's session cookie.
 */
class AdminSessionManager extends SessionManager
{
    public function __construct(Container $container)
    {
        parent::__construct($container);

        $app = $container->make('config');
        $admin = (array) $app->get('admin.session', []);

        // Every session.* read by the parent class comes from this copy.
        $this->config = new Repository([
            'session' => array_merge((array) $app->get('session', []), [
                'cookie' => $admin['cookie'] ?? 'gocha_admin_session',
                'path' => $admin['path'] ?? '/admin',
                'same_site' => $admin['same_site'] ?? 'strict',
                'http_only' => true,
                'secure' => $admin['secure'] ?? true,
                'partitioned' => false,
                // Server-side lifetime. The idle timeout is enforced per request on top.
                'lifetime' => (int) ($admin['absolute_minutes'] ?? 480),
                // No expiry on the cookie: closing the browser ends it.
                'expire_on_close' => true,
                // Own folder. Session clean-up deletes every file older than the
                // store's lifetime: in the app's folder that would be every app
                // session older than the admin's 8 hours.
                'files' => $admin['files'] ?? storage_path('framework/admin-sessions'),
            ]),
        ]);
    }

    protected function createNativeDriver()
    {
        $this->container->make('files')->ensureDirectoryExists($this->config->get('session.files'), 0700);

        return parent::createNativeDriver();
    }

    /**
     * Only the file driver has storage of its own. With any other driver the
     * storage is shared with the app's sessions (one table, one cache), so the
     * admin store must never run clean-up on it with its shorter lifetime.
     */
    public function ownsStorage(): bool
    {
        return $this->getDefaultDriver() === 'file';
    }
}
