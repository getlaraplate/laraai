<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\Translation;

use Closure;
use Illuminate\Bus\Dispatcher;
use Override;

/**
 * Counts the commands dispatched without keeping them, and tells how far a query log had grown at the first one.
 */
final class CountingBusDispatcher extends Dispatcher
{
    public int $dispatched = 0;

    public ?int $queriesAtFirstDispatch = null;

    /**
     * @param  Closure(): int  $queryCount
     */
    public function __construct(\Illuminate\Contracts\Container\Container $container, private readonly Closure $queryCount)
    {
        parent::__construct($container);
    }

    #[Override]
    public function dispatch($command): mixed
    {
        $this->queriesAtFirstDispatch ??= ($this->queryCount)();
        $this->dispatched++;

        return null;
    }
}
