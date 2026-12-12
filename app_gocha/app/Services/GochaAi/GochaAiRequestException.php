<?php

namespace App\Services\GochaAi;

use RuntimeException;

/** The request cannot be answered (AI off for this person, an empty message). Its message is a fixed sentence for the user. */
final class GochaAiRequestException extends RuntimeException
{
}
