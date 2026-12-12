<?php

namespace App\Services\Ai\Tools;

final class ToolMode
{
    /** Looks something up for the person. Returns data. */
    public const READ_ONLY = 'readOnly';

    /** Prepares something the person must confirm in the app. Returns a ToolDraft. */
    public const DRAFT_ONLY = 'draftOnly';

    /** Name prefixes by mode. A tool named for an action cannot be registered. */
    public const PREFIXES = [
        self::READ_ONLY => ['search_', 'get_', 'list_', 'find_'],
        self::DRAFT_ONLY => ['draft_'],
    ];
}
