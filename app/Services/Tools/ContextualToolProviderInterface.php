<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Tools;

use Laraplate\AI\Services\Assistance\AssistantAccessContext;

interface ContextualToolProviderInterface
{
    /**
     * @return list<ToolDefinition>
     */
    public function tools(AssistantAccessContext $context): array;
}
