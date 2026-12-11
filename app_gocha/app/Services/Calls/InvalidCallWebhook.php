<?php

namespace App\Services\Calls;

use RuntimeException;

/** A webhook that is unsigned, wrongly signed, expired or unreadable. The message is safe to log. */
class InvalidCallWebhook extends RuntimeException {}
