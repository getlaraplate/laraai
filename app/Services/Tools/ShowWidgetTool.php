<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Tools;

use Laraplate\AI\Data\WidgetObject;
use Laraplate\AI\Services\Assistance\Widgets\GraphWidgetRequest;
use Laraplate\AI\Services\Assistance\Widgets\WidgetObjectCollector;
use Laraplate\Core\Services\Crud\Aggregate\AggregateLimits;

/**
 * Lets the model show the user a figure, a chart or the relation map of a record in its message. The model writes
 * the request, never the numbers: the application validates the request, runs it once so the model can say what it
 * shows, and puts the request in the message for the client to run and render with the session of the user.
 *
 * The definition is built from the types of the run ({@see WidgetObjectCollector::types()}): the enum lists them,
 * and the descriptions speak only of them, so the model is never offered a type it cannot use.
 */
final readonly class ShowWidgetTool
{
    public const string NAME = 'show_widget';

    /**
     * The calls a turn may make beyond the objects a message holds, so that the model can correct a refused request.
     */
    private const int RETRIES = 2;

    private const array TYPE_MEANINGS = [
        WidgetObject::TYPE_KPI => 'kpi for one figure',
        WidgetObject::TYPE_CHART => 'chart for figures by group or over time',
        WidgetObject::TYPE_GRAPH => 'graph for the relation map of one record',
    ];

    public function __construct(private WidgetObjectCollector $collector) {}

    public function definition(): ToolDefinition
    {
        $types = $this->collector->types();
        $figures = array_intersect($types, WidgetObjectCollector::TYPES) !== [];
        $graphs = in_array(WidgetObject::TYPE_GRAPH, $types, true);
        $parameters = [
            ['name' => 'type', 'type' => 'string', 'enum' => $types, 'description' => implode(', ', array_map(static fn (string $type): string => self::TYPE_MEANINGS[$type], $types)) . '. Only a type the page can show.'],
            ['name' => 'title', 'type' => 'string', 'description' => 'A short title in plain text in the language of the user, without markup or links.', 'maxLength' => WidgetObjectCollector::MAX_TITLE_LENGTH],
            ['name' => 'request', 'type' => 'string', 'description' => $this->requestDescription($figures, $graphs), 'maxLength' => WidgetObjectCollector::MAX_REQUEST_LENGTH],
        ];

        if ($figures) {
            $parameters[] = ['name' => 'variant', 'type' => 'string', 'required' => false, 'enum' => WidgetObjectCollector::VARIANTS, 'description' => 'For a chart only: bar, ranking, line (a group_by on a time bucket) or donut (a limit of at most 8, with other for the rest). Leave it out for a kpi' . ($graphs ? ' or a graph.' : '.')];
            $parameters[] = ['name' => 'format', 'type' => 'string', 'required' => false, 'description' => 'Optional format of the figures as JSON text: {"style": "number"|"currency"|"percent", "currency"?: three capital letters, "max_fraction_digits"?: 0 to 4, "compact"?: true|false}.' . ($graphs ? ' Leave it out for a graph.' : ''), 'maxLength' => WidgetObjectCollector::MAX_FORMAT_LENGTH];
        }

        return new ToolDefinition(
            name: self::NAME,
            description: $this->description($figures, $graphs),
            parameters: $parameters,
            riskLevel: 'low',
            handler: fn (mixed $type = null, mixed $title = null, mixed $request = null, mixed $variant = null, mixed $format = null): string => $this->collector->show($type, $title, $request, $variant, $format),
            maxRuns: AggregateLimits::fromConfig()->maxObjectsPerMessage + self::RETRIES,
        );
    }

    private function description(bool $figures, bool $graphs): string
    {
        $what = match (true) {
            $figures && $graphs => 'Show the user a figure (kpi) or a chart that the application computes from the records of an entity you may summarize, or a graph: the relation map of one record. ',
            $figures => 'Show the user a figure (kpi) or a chart that the application computes from the records of an entity you may summarize. ',
            default => 'Show the user the relation map (graph) of one record, which the application builds from the records the user may read. ',
        };

        return $what
            . 'You write the request, never the numbers: the application runs it with the permissions of the user and renders the object in your answer. '
            . ($figures ? 'A kpi shows one figure, with no group_by or with a group_by on a time bucket for its trend; a chart needs a group_by and a variant. ' : '')
            . 'Each object of an answer shows a different request. The result gives you the ' . ($figures ? 'figures' : 'counts') . ' so that you can say what the object shows: never state one that is not in it.';
    }

    /**
     * The shape of the request, for the types of the run only.
     */
    private function requestDescription(bool $figures, bool $graphs): string
    {
        $aggregate = 'The aggregate request as JSON text: {"resource": "module/entity", "measures": [{"fn": "count"} or {"fn": "sum|avg|min|max", "field": column}], "group_by"?: {"field", "bucket"?: day|week|month|quarter|year, "label"?}, "period"?: {"field", and one of "last": {"n", "unit"}, "preset", or "from" and "to" as YYYY-MM-DD}, "filters"?: a list of {property, operator, value} or of groups {operator: and|or, filters: [...]}, "sort"?: {"by": measure|key, "dir": asc|desc}, "limit"?, "other"?: true, "compare"?: "previous_period"}. A bucket needs a period on the same field; other needs a limit.';
        $graph = 'The graph request as JSON text: {"resource": "module/entity", "id": the key of the record, "relations": [1 to ' . GraphWidgetRequest::MAX_RELATIONS . ' distinct relation paths such as "roles" or "roles.permissions"], "depth"?: 1 or ' . GraphWidgetRequest::MAX_DEPTH . ' (1 by default; a path has at most as many steps as the depth), "node_detail"?: "minimal"|"summary"} and nothing else.';

        return match (true) {
            $figures && $graphs => $aggregate . ' For a graph: ' . lcfirst($graph),
            $figures => $aggregate,
            default => $graph,
        };
    }
}
