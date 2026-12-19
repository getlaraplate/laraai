<?php

declare(strict_types=1);

namespace Laraplate\AI\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Laraplate\AI\Ai\Rag\DocumentationIndexProfile;
use Laraplate\AI\Ai\Rag\Judge\RelevanceJudgeStage;
use Laraplate\AI\Ai\Rag\Retrieval\DeveloperDocumentationRetrieval;
use Laraplate\AI\Ai\Rag\Retrieval\InAppDocumentationRetrieval;
use Laraplate\AI\Console\Concerns\WritesJsonReport;
use Laraplate\AI\Services\Assistance\AssistantAccessContext;
use Laraplate\AI\Services\Documentation\Evaluation\DocumentationEvaluationDataset;
use Laraplate\AI\Services\Documentation\Evaluation\DocumentationEvaluationService;
use Override;
use Throwable;

final class EvaluateDocumentationCommand extends Command
{
    use WritesJsonReport;

    #[Override]
    protected $signature = 'test:ai:evaluate-documentation
                            {--module= : Module that owns the dataset}
                            {--index=user : Documentation index profile (user|developer)}
                            {--dataset= : Path to an evaluation dataset}
                            {--output= : New JSON report path}
                            {--force : Replace an existing report}';

    #[Override]
    protected $description = 'Evaluate documentation RAG retrieval for a module without calling the chat model (the user index goes through the relevance judge when it is on) <fg=magenta>(✨ Laraplate\\AI)</fg=magenta>';

    public function handle(
        DocumentationEvaluationService $evaluation,
        InAppDocumentationRetrieval $retrieval,
        DeveloperDocumentationRetrieval $developerRetrieval,
        Filesystem $files,
        RelevanceJudgeStage $judge,
    ): int {
        $module = $this->optionString('module');
        $index = $this->optionString('index') ?? 'user';
        $dataset_path = $this->optionString('dataset');
        $output_path = $this->optionString('output');

        if ($module === null || $dataset_path === null || $output_path === null) {
            $this->error('The --module, --dataset, and --output options are required.');

            return self::FAILURE;
        }

        try {
            $output_issue = $this->outputPathIssue($files, $output_path);

            if ($output_issue !== null) {
                $this->error($output_issue);

                return self::FAILURE;
            }

            $dataset = DocumentationEvaluationDataset::fromFile($dataset_path);

            if ($dataset->module !== $module || $dataset->indexProfile !== $index) {
                $this->error('The dataset module or index does not match the requested options.');

                return self::FAILURE;
            }

            $profile = DocumentationIndexProfile::tryFrom($index);

            if ($profile === null) {
                $this->error('The documentation index must be user or developer.');

                return self::FAILURE;
            }

            [$driver, $retrieve] = $profile === DocumentationIndexProfile::Developer
                ? ['developer-documentation', static fn (string $question, AssistantAccessContext $access): array => $developerRetrieval->retrieve($question)]
                : ['in-app-documentation', static fn (string $question, AssistantAccessContext $access): array => $judge->run(
                    $question,
                    $retrieval->retrieve($question, $access),
                    static fn (string $query): array => $retrieval->retrieve($query, $access),
                )->documents];

            $report = $evaluation->evaluate($dataset, $driver, $retrieve);

            $this->writeReport($files, $output_path, $report);

            $this->info(sprintf('Evaluated %d documentation cases.', $report['case_count']));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Documentation evaluation failed.');

            return self::FAILURE;
        }
    }
}
