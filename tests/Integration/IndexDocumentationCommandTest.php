<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Laraplate\AI\Ai\Rag\DocumentationIndexProfile;
use Laraplate\AI\Console\IndexDocumentationCommand;
use Laraplate\AI\Services\DocumentationService;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function (): void {
    Config::set('ai.features.faq.enabled', true);
});

it('returns failure when FAQ disabled', function (): void {
    Config::set('ai.features.faq.enabled', false);

    $mock = Mockery::mock(DocumentationService::class);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE);
});

it('returns failure when path does not exist', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--path' => '/nonexistent/path/12345']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE);
});

it('calls documentationService indexDocuments and shows count', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->with(null, false, DocumentationIndexProfile::Developer, Mockery::type(Closure::class))
        ->andReturn(42);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('42');
});

it('passes full flag to documentationService', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->with(null, true, DocumentationIndexProfile::Developer, Mockery::type(Closure::class))
        ->andReturn(3);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--full' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('3');
});

it('warns that full indexing resets the in-process memory store', function (): void {
    Config::set('ai.features.faq.vector_store', 'memory');

    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->with(null, true, DocumentationIndexProfile::Developer, Mockery::type(Closure::class))
        ->andReturn(3);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--full' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('Vector store driver is "memory"')
        ->and($tester->getDisplay())->toContain('3');
});

it('returns failure on exception', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->with(null, false, DocumentationIndexProfile::Developer, Mockery::type(Closure::class))
        ->andThrow(new Exception('Indexing error'));
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE)
        ->and($tester->getDisplay())->toContain('Indexing error');
});

it('indexes the explicitly selected user corpus', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->with(null, false, DocumentationIndexProfile::User, Mockery::type(Closure::class))
        ->andReturn(2);
    $mock->shouldReceive('unmatchedPermissionRequirements')->once()->with(null)->andReturn([]);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--profile' => 'user']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('2');
});

it('rejects an invalid documentation profile', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldNotReceive('indexDocuments');
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--profile' => 'unsafe']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE);
});

it('stops with a readable error naming the file and the value of an unknown audience', function (): void {
    $tmp_dir = sys_get_temp_dir() . '/ai-command-bad-audience-' . uniqid();
    mkdir($tmp_dir, 0755, true);
    file_put_contents($tmp_dir . '/wrong.md', "---\naudience: admin\n---\n# Wrong\n\nBody.");
    Config::set('ai.features.faq.vector_store', 'memory');
    app()->instance(DocumentationService::class, new DocumentationService);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);

    try {
        $tester->execute(['--path' => $tmp_dir, '--profile' => 'all', '--full' => true]);

        expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE)
            ->and($tester->getDisplay())->toContain('Indexing failed')
            ->and($tester->getDisplay())->toContain('wrong.md')
            ->and($tester->getDisplay())->toContain('"admin"')
            ->and($tester->getDisplay())->not->toContain('Indexed');
    } finally {
        File::deleteDirectory($tmp_dir);
    }
});

it('prints one plain line per batch when the console is not interactive', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->andReturnUsing(function (?string $path, bool $full, DocumentationIndexProfile $profile, Closure $onProgress): int {
            $onProgress(0, 150, ['docs/a.md', 'docs/b.md', 'docs/c.md', 'docs/d.md']);
            $onProgress(100, 150, ['docs/e.md']);
            $onProgress(150, 150, []);

            return 150;
        });
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute([], ['interactive' => false]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('Indexing the developer documentation: 0/150 chunks, docs/a.md, docs/b.md (+2 more)')
        ->and($tester->getDisplay())->toContain('Indexing the developer documentation: 100/150 chunks, docs/e.md')
        ->and(mb_substr_count($tester->getDisplay(), 'chunks,'))->toBe(2);
});

it('draws a progress bar with the file being indexed when the console is interactive', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->andReturnUsing(function (?string $path, bool $full, DocumentationIndexProfile $profile, Closure $onProgress): int {
            $onProgress(0, 150, ['docs/a.md']);
            $onProgress(100, 150, ['docs/b.md']);
            $onProgress(150, 150, []);

            return 150;
        });
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute([], ['interactive' => true]);

    $drawn = $tester->getDisplay();

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($drawn)->toContain('Indexing the developer documentation')
        ->and($drawn)->toContain('docs/a.md')
        ->and($drawn)->toContain('docs/b.md')
        ->and($drawn)->toContain('150 / 150');
});

it('draws the bar in the error state and reports the failure when the indexing stops midway', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')
        ->once()
        ->andReturnUsing(function (?string $path, bool $full, DocumentationIndexProfile $profile, Closure $onProgress): never {
            $onProgress(0, 150, ['docs/a.md']);

            throw new Exception('Elasticsearch said no');
        });
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute([], ['interactive' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE)
        ->and($tester->getDisplay())->toContain('Indexing failed: Elasticsearch said no')
        ->and($tester->getDisplay())->toContain('0 / 150');
});

it('runs a diff and reports what it wrote, left alone and removed', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('syncDocuments')
        ->once()
        ->with(null, DocumentationIndexProfile::Developer, Mockery::type(Closure::class), false)
        ->andReturn(['sources' => 20, 'changed' => 2, 'unchanged' => 17, 'removed' => 1, 'chunks' => 9, 'to_write' => [], 'to_remove' => [], 'dry_run' => false]);
    $mock->shouldNotReceive('indexDocuments');
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--diff' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('The developer documentation: 2 of 20 sources written (9 chunks), 17 unchanged, 1 removed from the index.');
});

it('runs one diff for each selected profile', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('syncDocuments')
        ->once()
        ->with(null, DocumentationIndexProfile::Developer, Mockery::type(Closure::class), false)
        ->andReturn(['sources' => 1, 'changed' => 0, 'unchanged' => 1, 'removed' => 0, 'chunks' => 0, 'to_write' => [], 'to_remove' => [], 'dry_run' => false]);
    $mock->shouldReceive('syncDocuments')
        ->once()
        ->with(null, DocumentationIndexProfile::User, Mockery::type(Closure::class), false)
        ->andReturn(['sources' => 3, 'changed' => 3, 'unchanged' => 0, 'removed' => 0, 'chunks' => 11, 'to_write' => [], 'to_remove' => [], 'dry_run' => false]);
    $mock->shouldReceive('unmatchedPermissionRequirements')->once()->with(null)->andReturn([]);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--diff' => true, '--profile' => 'all']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('The developer documentation: 0 of 1 sources written')
        ->and($tester->getDisplay())->toContain('The user documentation: 3 of 3 sources written (11 chunks)');
});

it('refuses --full together with --diff, and indexes nothing', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldNotReceive('indexDocuments');
    $mock->shouldNotReceive('syncDocuments');
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--full' => true, '--diff' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE)
        ->and($tester->getDisplay())->toContain('--full and --diff exclude each other');
});

it('reports a diff that cannot run, such as one on a store that is not elasticsearch', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('syncDocuments')->once()->andThrow(new RuntimeException('A diff needs the elasticsearch vector store, and the driver is "memory".'));
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--diff' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE)
        ->and($tester->getDisplay())->toContain('Indexing failed: A diff needs the elasticsearch vector store');
});

it('lists, on a dry run, the sources a diff would write and remove', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('syncDocuments')
        ->once()
        ->with(null, DocumentationIndexProfile::Developer, Mockery::type(Closure::class), true)
        ->andReturn([
            'sources' => 20, 'changed' => 2, 'unchanged' => 17, 'removed' => 1, 'chunks' => 9,
            'to_write' => ['faq-module-Core/VERSIONING_DEVELOPER.md', 'faq-module-Core/MODULE.md'],
            'to_remove' => ['faq-module-Core/OLD.md'],
            'dry_run' => true,
        ]);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--diff' => true, '--dry-run' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('dry run (nothing was embedded, written or removed): 2 of 20 sources would be written (9 chunks), 17 are unchanged, 1 would be removed.')
        ->and($tester->getDisplay())->toContain('Would write faq-module-Core/VERSIONING_DEVELOPER.md')
        ->and($tester->getDisplay())->toContain('Would remove faq-module-Core/OLD.md');
});

it('names the first sources of a long dry run and counts the rest', function (): void {
    $names = array_map(static fn (int $n): string => sprintf('faq-module-Core/page-%02d.md', $n), range(1, 23));

    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('syncDocuments')
        ->once()
        ->andReturn(['sources' => 23, 'changed' => 23, 'unchanged' => 0, 'removed' => 0, 'chunks' => 40, 'to_write' => $names, 'to_remove' => [], 'dry_run' => true]);
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--diff' => true, '--dry-run' => true]);

    expect($tester->getDisplay())->toContain('Would write faq-module-Core/page-20.md')
        ->and($tester->getDisplay())->not->toContain('page-21.md')
        ->and($tester->getDisplay())->toContain('... and 3 more');
});

it('refuses --dry-run without --diff, and indexes nothing', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldNotReceive('indexDocuments');
    $mock->shouldNotReceive('syncDocuments');
    app()->instance(DocumentationService::class, $mock);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute(['--dry-run' => true]);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::FAILURE)
        ->and($tester->getDisplay())->toContain('--dry-run belongs to --diff');
});

/**
 * @param  array<string, mixed>  $options
 */
function run_index_command_with_unmatched(DocumentationService $service, array $options): CommandTester
{
    app()->instance(DocumentationService::class, $service);

    $command = new IndexDocumentationCommand;
    $command->setLaravel(app());

    $tester = new CommandTester($command);
    $tester->execute($options);

    return $tester;
}

it('warns about a permission requirement that matches no permission and still succeeds', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')->once()->andReturn(4);
    $mock->shouldReceive('unmatchedPermissionRequirements')->once()->with(null)->andReturn([
        ['document' => 'core/docs/rag/A_USER.md', 'requirement' => 'cms_contenst.*'],
    ]);

    $tester = run_index_command_with_unmatched($mock, ['--profile' => 'user']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('Indexed 4 document chunks.')
        ->and($tester->getDisplay())->toContain('1 permission requirement(s) of the user documentation match no permission')
        ->and($tester->getDisplay())->toContain('core/docs/rag/A_USER.md: cms_contenst.*');
});

it('does not check the requirements when only the developer documentation is indexed', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')->once()->andReturn(4);
    $mock->shouldNotReceive('unmatchedPermissionRequirements');

    $tester = run_index_command_with_unmatched($mock, ['--profile' => 'developer']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->not->toContain('permission requirement');
});

it('reports the same warning after a dry run, which writes nothing', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('syncDocuments')
        ->once()
        ->with('/tmp', DocumentationIndexProfile::User, Mockery::type(Closure::class), true)
        ->andReturn(['sources' => 1, 'changed' => 1, 'unchanged' => 0, 'removed' => 0, 'chunks' => 2, 'to_write' => ['a'], 'to_remove' => [], 'dry_run' => true]);
    $mock->shouldReceive('unmatchedPermissionRequirements')->once()->with('/tmp')->andReturn([
        ['document' => 'a.md', 'requirement' => '*.delet'],
    ]);

    $tester = run_index_command_with_unmatched($mock, ['--diff' => true, '--dry-run' => true, '--profile' => 'user', '--path' => '/tmp']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('dry run')
        ->and($tester->getDisplay())->toContain('a.md: *.delet');
});

it('lists at most twenty unmatched requirements and counts the rest', function (): void {
    $entries = array_map(
        static fn (int $n): array => ['document' => sprintf('doc-%02d.md', $n), 'requirement' => 'nope.*'],
        range(1, 23),
    );
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')->once()->andReturn(1);
    $mock->shouldReceive('unmatchedPermissionRequirements')->once()->andReturn($entries);

    $tester = run_index_command_with_unmatched($mock, ['--profile' => 'user']);

    expect($tester->getDisplay())->toContain('23 permission requirement(s)')
        ->and($tester->getDisplay())->toContain('doc-20.md: nope.*')
        ->and($tester->getDisplay())->not->toContain('doc-21.md')
        ->and($tester->getDisplay())->toContain('... and 3 more');
});

it('says when the requirements could not be checked and does not fail the run', function (): void {
    $mock = Mockery::mock(DocumentationService::class);
    $mock->shouldReceive('indexDocuments')->once()->andReturn(1);
    $mock->shouldReceive('unmatchedPermissionRequirements')->once()->andThrow(new RuntimeException('no database'));

    $tester = run_index_command_with_unmatched($mock, ['--profile' => 'user']);

    expect($tester->getStatusCode())->toBe(IndexDocumentationCommand::SUCCESS)
        ->and($tester->getDisplay())->toContain('were not checked: no database');
});
