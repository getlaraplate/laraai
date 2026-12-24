<?php

declare(strict_types=1);

namespace Laraplate\AI\Enums;

/**
 * How the in-app assistant answers a message. `Chat` is the normal answer; `Analysis` answers by
 * perspectives over one content source, and falls back to the normal answer when it cannot.
 */
enum AssistantMode: string
{
    case Chat = 'chat';
    case Analysis = 'analysis';
}
