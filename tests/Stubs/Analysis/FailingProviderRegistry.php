<?php

declare(strict_types=1);

namespace Modules\AI\Tests\Stubs\Analysis;

use Modules\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Modules\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Override;
use RuntimeException;

/**
 * A provider registry that answers like the real one, except the named method, which throws.
 */
final readonly class FailingProviderRegistry implements ApplicationContentRetrievalProviderRegistryInterface
{
    private ApplicationContentRetrievalProviderRegistry $registry;

    public function __construct(private string $failing)
    {
        $this->registry = new ApplicationContentRetrievalProviderRegistry;
    }

    #[Override]
    public function register(ApplicationContentRetrievalProviderInterface $provider): void
    {
        $this->registry->register($provider);
    }

    #[Override]
    public function providerFor(string $source): ?ApplicationContentRetrievalProviderInterface
    {
        $this->failIf('providerFor');

        return $this->registry->providerFor($source);
    }

    #[Override]
    public function descriptorFor(string $source): ?ApplicationContentSourceDescriptor
    {
        $this->failIf('descriptorFor');

        return $this->registry->descriptorFor($source);
    }

    #[Override]
    public function descriptors(): array
    {
        $this->failIf('descriptors');

        return $this->registry->descriptors();
    }

    private function failIf(string $method): void
    {
        if ($method === $this->failing) {
            throw new RuntimeException('scripted registry failure');
        }
    }
}
