<?php

namespace App\Support;

/**
 * Hosts that serve Google Maps / Google Business Profile photos (3-07).
 *
 * Gocha never imports Google-hosted photos: Places terms forbid storing them,
 * and many are customer photos that cannot be told apart from the owner's
 * (PLAN Phase 3 feasibility). A website image on one of these hosts is refused
 * before any request, and so is a redirect to one.
 *
 * This also refuses images a site keeps on Blogger or Google Sites hosting
 * (`googleusercontent.com`): we cannot tell those from Maps photos by URL.
 * Google Cloud Storage buckets (`storage.googleapis.com`,
 * `firebasestorage.googleapis.com`) are the business's own files and stay allowed.
 */
final class GoogleHostedImage
{
    /** A host equal to one of these, or ending in "." plus one of these, is refused. */
    private const SUFFIXES = [
        'googleusercontent.com',
        'ggpht.com',
        'gstatic.com',
        'googleapis.com',
        'goo.gl',
        'g.page',
    ];

    /** googleapis.com hosts that are plain file storage, not Maps or Places. */
    private const ALLOWED = [
        'storage.googleapis.com',
        'firebasestorage.googleapis.com',
    ];

    public const REASON = 'google_hosted';

    public static function matches(string $host): bool
    {
        $host = rtrim(strtolower(trim($host)), '.');
        if ($host === '') {
            return false;
        }

        foreach (self::ALLOWED as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return false;
            }
        }

        foreach (self::SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        // google.com, maps.google.com, www.google.co.uk, google.de ...
        return preg_match('/(^|\.)google\.(com?\.)?[a-z]{2,3}$/', $host) === 1;
    }
}
