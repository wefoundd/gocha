<?php

namespace App\Services\WebsiteReader;

/**
 * robots.txt for one origin, read the way RFC 9309 describes: the group for
 * our own product token if there is one, otherwise the "*" group; the longest
 * matching rule wins and Allow wins a tie; "*" and a trailing "$" are the
 * only wildcards. Matching is done without regular expressions, so a hostile
 * robots.txt cannot make it slow.
 */
final class RobotsRules
{
    /** robots.txt was read and its rules apply. */
    public const POLICY_RULES = 'rules';

    /** robots.txt answered 4xx: there is none, so everything is allowed (RFC 9309 2.3.1.3). */
    public const POLICY_UNAVAILABLE_ALLOW_ALL = 'unavailable_allow_all';

    /** robots.txt could not be reached (5xx, 429, network error, bad redirect): nothing is allowed (RFC 9309 2.3.1.4). */
    public const POLICY_UNREACHABLE_DISALLOW_ALL = 'unreachable_disallow_all';

    private const MAX_RULES = 1000;

    private const MAX_PATTERN_LENGTH = 1000;

    /**
     * @param  list<array{allow: bool, pattern: string}>  $rules
     */
    private function __construct(public readonly string $policy, private readonly array $rules) {}

    public static function allowAll(): self
    {
        return new self(self::POLICY_UNAVAILABLE_ALLOW_ALL, []);
    }

    public static function disallowAll(): self
    {
        return new self(self::POLICY_UNREACHABLE_DISALLOW_ALL, [['allow' => false, 'pattern' => '/']]);
    }

    public static function parse(string $body, string $productToken): self
    {
        $productToken = strtolower($productToken);
        $groups = ['own' => [], 'any' => []];
        $current = [];          // which of own/any the open group feeds
        $lastWasAgent = false;
        $count = 0;

        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            $hash = strpos($line, '#');
            if ($hash !== false) {
                $line = substr($line, 0, $hash);
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));

            if ($key === 'user-agent') {
                if (! $lastWasAgent) {
                    $current = [];
                }
                $lastWasAgent = true;
                // "GochaBot", "gochabot/1.0": compare the product token only.
                $agent = strtolower($value);
                if ($agent === '*') {
                    $current['any'] = true;
                } elseif (preg_match('/^[a-z_-]+/', $agent, $m) === 1 && $m[0] === $productToken) {
                    $current['own'] = true;
                }

                continue;
            }

            if ($key !== 'allow' && $key !== 'disallow') {
                // Sitemap, Crawl-delay and unknown lines do not close a group.
                continue;
            }
            $lastWasAgent = false;

            if ($value === '' || $current === [] || $count >= self::MAX_RULES || strlen($value) > self::MAX_PATTERN_LENGTH) {
                continue;   // an empty Disallow means "no restriction"
            }
            $count++;
            foreach (array_keys($current) as $bucket) {
                $groups[$bucket][] = ['allow' => $key === 'allow', 'pattern' => $value];
            }
        }

        return new self(self::POLICY_RULES, $groups['own'] !== [] ? $groups['own'] : $groups['any']);
    }

    public function isAllowed(string $pathAndQuery): bool
    {
        if ($pathAndQuery === '/robots.txt') {
            return true;
        }

        $bestLength = -1;
        $allowed = true;
        foreach ($this->rules as $rule) {
            if (! self::matches($rule['pattern'], $pathAndQuery)) {
                continue;
            }
            $length = strlen($rule['pattern']);
            if ($length > $bestLength || ($length === $bestLength && $rule['allow'])) {
                $bestLength = $length;
                $allowed = $rule['allow'];
            }
        }

        return $allowed;
    }

    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        if ($anchored) {
            $pattern = substr($pattern, 0, -1);
        }

        $parts = explode('*', $pattern);
        $first = array_shift($parts);
        if (! str_starts_with($path, $first)) {
            return false;
        }
        $position = strlen($first);

        if ($parts === []) {
            return ! $anchored || $position === strlen($path);
        }

        $last = $anchored ? array_pop($parts) : null;
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $found = strpos($path, $part, $position);
            if ($found === false) {
                return false;
            }
            $position = $found + strlen($part);
        }

        if ($last === null) {
            return true;
        }

        return strlen($path) - strlen($last) >= $position && str_ends_with($path, $last);
    }
}
