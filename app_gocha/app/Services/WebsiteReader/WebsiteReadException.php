<?php

namespace App\Services\WebsiteReader;

use RuntimeException;

/**
 * Every way a website read can be refused or fail (3-04). Carries a short
 * reason code only: never page content, so it is safe to store and to log.
 */
class WebsiteReadException extends RuntimeException
{
    public const INVALID_URL = 'invalid_url';

    public const SCHEME_NOT_ALLOWED = 'scheme_not_allowed';

    public const USERINFO_NOT_ALLOWED = 'userinfo_not_allowed';

    public const PORT_NOT_ALLOWED = 'port_not_allowed';

    public const HOST_NOT_ALLOWED = 'host_not_allowed';

    public const ADDRESS_BLOCKED = 'address_blocked';

    public const DNS_FAILED = 'dns_failed';

    public const TOO_MANY_REDIRECTS = 'too_many_redirects';

    public const BAD_REDIRECT = 'bad_redirect';

    public const OFF_SITE = 'off_site';

    public const CONNECT_FAILED = 'connect_failed';

    public const TIMEOUT = 'timeout';

    public const HTTP_ERROR = 'http_error';

    public const NOT_HTML = 'not_html';

    /** Image mode (3-07): the answer is not a JPEG, PNG, WebP or GIF. */
    public const NOT_IMAGE = 'not_image';

    public const ROBOTS_DISALLOWED = 'robots_disallowed';

    public const ROBOTS_UNREACHABLE = 'robots_unreachable';

    public const BUDGET_EXCEEDED = 'budget_exceeded';

    public const SAVE_FAILED = 'save_failed';

    public const INTERNAL = 'internal';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
