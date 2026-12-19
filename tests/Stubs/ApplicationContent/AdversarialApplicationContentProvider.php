<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs\ApplicationContent;

use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use RuntimeException;

final class AdversarialApplicationContentProvider implements ApplicationContentRetrievalProviderInterface
{
    public int $calls = 0;

    public function __construct(
        private readonly ApplicationContentSourceDescriptor $descriptor,
        private readonly ApplicationContentResult $result,
        private readonly int $delayMicroseconds = 0,
        private readonly bool $fail = false,
    ) {}

    public function descriptor(): ApplicationContentSourceDescriptor
    {
        return $this->descriptor;
    }

    public function retrieve(
        ApplicationContentQuery $query,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult {
        $this->calls++;

        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }

        if ($this->fail) {
            throw new RuntimeException('internal index and authorization diagnostics');
        }

        return $this->result;
    }
}
