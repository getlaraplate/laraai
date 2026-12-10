<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Modules\AI\Ai\Embeddings\Switching\EmbeddingSwitchOrchestrator;
use Modules\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Modules\AI\Contracts\IEmbeddingService;
use Modules\AI\Database\Seeders\AIDatabaseSeeder;
use Modules\AI\Jobs\GenerateEmbeddingsJob;
use Modules\AI\Tests\Stubs\EmbeddableTestModel;
use Modules\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Modules\Core\Events\ModelPreProcessingCompleted;

beforeEach(function (): void {
    Event::fake([ModelPreProcessingCompleted::class]);
    $this->seed(AIDatabaseSeeder::class);
    $this->engine = Harness::boot();
    $this->records = Harness::corpus($this->engine, 'One', 'Two', 'Three');
});

/**
 * Advances the switch one pass at a time, calling `$grow` before each pass, until it stops running
 * or `$passes` passes ran, while the fake provider refuses `Two`.
 *
 * @param  Closure(int): void  $grow
 */
function rounds_drive(Closure $grow, int $passes = 40): EmbeddingSwitchState
{
    Harness::start(Harness::TARGET);
    $orchestrator = app(EmbeddingSwitchOrchestrator::class);

    return Harness::refusing(['Two'], static function () use ($orchestrator, $grow, $passes): EmbeddingSwitchState {
        $state = $orchestrator->advance();

        for ($pass = 0; $pass < $passes && $orchestrator->canAdvance($state); $pass++) {
            $grow($pass);
            $state = $orchestrator->advance();
        }

        return $state;
    });
}

it('fails the phase on a record that always fails while other records keep gaining rows of the target', function (): void {
    $state = rounds_drive(static function (int $pass): void {
        // The normal pipeline embeds a record created while the switch runs with the target.
        $record = new EmbeddableTestModel(['title' => "Grown {$pass}"]);
        $record->saveQuietly();
        new GenerateEmbeddingsJob($record, null, Harness::TARGET)->handle(app(IEmbeddingService::class));
    });

    expect($state->status)->toBe('failed')
        ->and($state->phase)->toBe('embeddings')
        ->and($state->error)->toContain('#' . $this->records[1]->getKey());
});

it('fails the phase past its round cap while the corpus keeps growing with records to embed', function (): void {
    $state = rounds_drive(static function (int $pass): void {
        $record = new EmbeddableTestModel(['title' => "Grown {$pass}"]);
        $record->saveQuietly();
    });

    // ceil(3 / 2000) * 2 + 3 = 5 rounds.
    expect($state->status)->toBe('failed')
        ->and($state->phase)->toBe('embeddings')
        ->and($state->error)->toContain('5 rounds')
        ->and($state->error)->toContain('#' . $this->records[1]->getKey());
});
