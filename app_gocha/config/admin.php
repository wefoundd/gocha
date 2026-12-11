<?php

// Web admin at /admin (docs/design/admin.md). Session auth with mandatory TOTP,
// kept apart from the Sanctum session the app uses.
return [

    // Off = every /admin URL answers 404.
    'enabled' => (bool) env('ADMIN_PANEL_ENABLED', true),

    'session' => [
        // Own cookie, only sent to /admin, never cross-site.
        'cookie' => env('ADMIN_SESSION_COOKIE', 'gocha_admin_session'),
        'path' => '/admin',
        'same_site' => 'strict',
        'http_only' => true,
        // Keep true outside local HTTP development.
        'secure' => (bool) env('ADMIN_SESSION_SECURE', true),

        // Folder for admin session files (file driver). Never the app's session folder.
        'files' => storage_path('framework/admin-sessions'),

        // Minutes without a request before the admin must sign in again.
        'idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 15),
        // Longest a session lives, however active.
        'absolute_minutes' => (int) env('ADMIN_SESSION_MAX_MINUTES', 480),
        // Minutes allowed between the password step and the 2FA step.
        'pending_minutes' => 10,
    ],

    'login' => [
        // Wrong passwords or codes in a row before the account is locked.
        'max_attempts' => (int) env('ADMIN_LOGIN_MAX_ATTEMPTS', 5),
        'lockout_minutes' => (int) env('ADMIN_LOGIN_LOCKOUT_MINUTES', 15),
        // Request limits per minute (on top of the lockout).
        'per_ip_per_minute' => 10,
        'per_email_per_minute' => 5,
        'two_factor_per_minute' => 10,
        // Code step, per account that passed the password step (any address).
        'two_factor_per_account_per_minute' => 10,
    ],

    // Current password / code asked again inside a signed-in session (account page).
    'reauth' => [
        // Wrong entries in one session before it is signed out.
        'max_failures' => 3,
        'per_minute' => 5,
    ],

    'password' => [
        'min_length' => 12,
    ],

    // Verification documents (3-17): the signed link on the admin page works
    // for this many minutes, and only with an admin session.
    'documents' => [
        'url_ttl_minutes' => (int) env('ADMIN_DOCUMENT_URL_MINUTES', 5),
    ],

    'two_factor' => [
        'issuer' => env('ADMIN_TOTP_ISSUER', 'Gocha Admin'),
        // Codes one step (30 s) before or after the current one are accepted.
        'window' => 1,
        'recovery_codes' => 8,
    ],
];
