<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Laraplate\Core\Models\User;

/**
 * One assistant turn in flight per user: a second one while the first still runs is refused with 429, so a
 * double click or a script cannot stack model calls. The lock expires on its own if a worker dies.
 */
final class AssistantTurnLock
{
    private const int TTL_SECONDS = 120;

    /**
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException with 429 when a turn of the user is running
     */
    public static function acquire(User $user): Lock
    {
        $lock = Cache::lock('assistant:turn:' . $user->getAuthIdentifier(), self::TTL_SECONDS);

        abort_unless($lock->get(), Response::HTTP_TOO_MANY_REQUESTS, 'An assistant turn is already running.', ['Retry-After' => '5']);

        return $lock;
    }
}
