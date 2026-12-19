<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchOrchestrator;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchState;
use Laraplate\AI\Ai\Embeddings\Switching\EmbeddingSwitchStore;
use Laraplate\AI\Contracts\IEmbeddingService;
use Laraplate\AI\Database\Seeders\AIDatabaseSeeder;
use Laraplate\AI\Jobs\GenerateEmbeddingsJob;
use Laraplate\AI\Tests\Stubs\EmbeddableTestModel;
use Laraplate\AI\Tests\Stubs\EmbeddingSwitchHarness as Harness;
use Laraplate\Core\Events\ModelPreProcessingCompleted;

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

it('computes the round cap of a state stored before it existed instead of failing on it', function (): void {
    app(EmbeddingSwitchStore::class)->put(EmbeddingSwitchState::fromJson(json_encode([
        'status' => 'running',
        'phase' => 'embeddings',
        'target' => Harness::TARGET,
        'previous' => Harness::ACTIVE,
        'total' => 3,
        'done' => 0,
        'rounds' => 2,
        'startedAt' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR)));

    $state = app(EmbeddingSwitchOrchestrator::class)->advance();

    expect($state->status)->toBe('running')
        ->and($state->maxRounds)->toBe(5)
        ->and($state->rounds)->toBe(3);
});
