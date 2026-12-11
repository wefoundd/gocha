<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A tiered call stopped before any request left the server (no key, a base
 * URL that is not allowed, a prompt larger than its reservation). Nothing can
 * have been billed, so the gate gives the budget estimate back.
 */
class OpenAiNotSentException extends RuntimeException {}
