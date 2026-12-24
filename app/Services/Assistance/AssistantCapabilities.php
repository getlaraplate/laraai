<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Assistance;

use function ai_config_bool;

use InvalidArgumentException;
use Laraplate\AI\Ai\Providers\ProviderFactory;
use Laraplate\AI\Data\WidgetObject;
use Laraplate\AI\Enums\AssistantProfile;
use Laraplate\AI\Services\Assistance\History\ConversationHistory;
use Laraplate\AI\Services\Assistance\Policies\AssistantPolicyCompiler;
use Laraplate\AI\Services\Assistance\Widgets\WidgetObjectCollector;
use Laraplate\Core\Services\Crud\Aggregate\AggregateLimits;

/**
 * What the in-app assistant offers an instance, as a client may learn it before it shows any
 * assistant surface. Nothing here depends on the user or on what the request carries.
 */
final readonly class AssistantCapabilities
{
    public const string PROPOSALS_CAPABILITY = 'ui_proposals';

    public const string READS_CAPABILITY = 'crud_reads';

    public const string WRITES_CAPABILITY = 'governed_writes';

    public const string WIDGETS_CAPABILITY = WidgetObjectCollector::CAPABILITY;

    public const string GRAPH_CAPABILITY = 'read_only_graph';

    public function __construct(private AssistantPolicyCompiler $policy_compiler) {}

    /**
     * The assistant's one switch is `features.chat.enabled`, off until an operator turns it on. It is
     * apart from the documentation: an assistant may serve information through its tools only.
     */
    public function enabled(): bool
    {
        return ai_config_bool('ai.features.chat.enabled', false);
    }

    /**
     * The assistant answers from the user documentation (`features.faq.enabled`). With it off the
     * assistant still serves what its tools reach, and reads no documentation.
     */
    public function help(): bool
    {
        return ai_config_bool('ai.features.faq.enabled', true);
    }

    /**
     * The chat provider chosen in Settings has what it needs to be called: a key, or a URL.
     */
    public function configured(): bool
    {
        return ProviderFactory::isConfigured();
    }

    /**
     * Proposals are offered when the policy compiled for the in-app profile with the capability
     * `ui_proposals` still allows a tool: the capability only holds the proposal tools, so an empty
     * result means that the catalog lacks the capability or that the profile does not grant it.
     */
    public function proposals(): bool
    {
        try {
            $policy = $this->policy_compiler->compile(AssistantProfile::InAppAssistance, [self::PROPOSALS_CAPABILITY]);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $policy->allowedTools !== [];
    }

    /**
     * Writes are offered when the policy compiled for the in-app profile with the capability
     * `governed_writes` still allows a tool, and the instance has opted an entity into a write
     * operation (`ai.features.tools.crud.entities`). Which entities and operations a given person
     * may use is decided per user, by the tools that are built for them.
     */
    public function writes(): bool
    {
        try {
            $policy = $this->policy_compiler->compile(AssistantProfile::InAppAssistance, [self::WRITES_CAPABILITY]);
        } catch (InvalidArgumentException) {
            return false;
        }

        if ($policy->allowedTools === []) {
            return false;
        }

        return $this->optsAnEntityInto(['create', 'update', 'delete', 'bulk_update', 'bulk_delete']);
    }

    /**
     * Widget objects are offered when the policy compiled for the in-app profile with the capability
     * `widget_objects` still allows a tool, as for {@see self::proposals()}.
     */
    public function widgets(): bool
    {
        try {
            $policy = $this->policy_compiler->compile(AssistantProfile::InAppAssistance, [self::WIDGETS_CAPABILITY]);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $policy->allowedTools !== [];
    }

    /**
     * The instance has opted an entity into `summarize` (`ai.features.tools.crud.entities`), which is
     * the operator's opt-in to the figures and charts of the assistant. Whether a given person may
     * read that entity is decided when the widget tool runs.
     */
    public function summaries(): bool
    {
        return $this->optsAnEntityInto(['summarize']);
    }

    /**
     * The types of object the backend can put in a message, none while {@see self::widgets()} is off:
     * the figure and the chart when an entity is opted into `summarize`, and the graph when the policy
     * compiled for the in-app profile with `read_only_graph` still allows `graph_expand`, whether or not
     * an entity is opted into `summarize`.
     *
     * @return list<string>
     */
    public function objects(): array
    {
        if (! $this->widgets()) {
            return [];
        }

        return [
            ...$this->summaries() ? [WidgetObject::TYPE_KPI, WidgetObject::TYPE_CHART] : [],
            ...$this->expandsGraphs() ? [WidgetObject::TYPE_GRAPH] : [],
        ];
    }

    /**
     * The assistant reads the earlier turns of a conversation before answering
     * (`features.chat.history.enabled`); a conversation can still turn it off for itself (`memory_enabled`).
     */
    public function history(): bool
    {
        return ConversationHistory::enabled();
    }

    /**
     * `POST /app/ai/agent` streams the run as lifecycle events and complete validated messages.
     */
    public function streaming(): bool
    {
        return true;
    }

    /**
     * @return array{enabled: bool, configured: bool, features: array{help: bool, proposals: bool, writes: bool, streaming: bool, history: bool, objects: list<string>}, limits: array{aggregate: array{max_measures: int, max_groups: int, max_points: int, max_period_days: int}}}
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled(),
            'configured' => $this->configured(),
            'features' => [
                'help' => $this->help(),
                'proposals' => $this->proposals(),
                'writes' => $this->writes(),
                'streaming' => $this->streaming(),
                'history' => $this->history(),
                'objects' => $this->objects(),
            ],
            'limits' => [
                'aggregate' => AggregateLimits::fromConfig()->toArray(),
            ],
        ];
    }

    /**
     * The policy compiled for the in-app profile with `read_only_graph` still allows the expansion a
     * graph object runs.
     */
    private function expandsGraphs(): bool
    {
        try {
            $policy = $this->policy_compiler->compile(AssistantProfile::InAppAssistance, [self::GRAPH_CAPABILITY]);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $policy->allowsTool(WidgetObjectCollector::GRAPH_TOOL);
    }

    /**
     * Whether `ai.features.tools.crud.entities` lists one of the operations for an entity.
     *
     * @param  list<string>  $operations  in lower case
     */
    private function optsAnEntityInto(array $operations): bool
    {
        $entities = config('ai.features.tools.crud.entities', []);

        foreach (is_array($entities) ? $entities : [] as $listed) {
            foreach (is_array($listed) ? $listed : [] as $operation) {
                if (is_string($operation) && in_array(mb_strtolower($operation), $operations, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
