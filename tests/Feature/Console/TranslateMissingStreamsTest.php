<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laraplate\AI\Console\TranslateMissingCommand;
use Laraplate\AI\Jobs\TranslateModelJob;
use Laraplate\AI\Tests\Stubs\TranslatableMissingTestModel;
use Laraplate\AI\Tests\Stubs\Translation\CountingBusDispatcher;
use Laraplate\AI\Tests\Stubs\Translation\FixedTranslatableModelClassNames;
use Symfony\Component\Console\Tester\CommandTester;

function streamsMissingCommand(): TranslateMissingCommand
{
    $command = new TranslateMissingCommand(new FixedTranslatableModelClassNames([TranslatableMissingTestModel::class]));
    $command->setLaravel(app());

    return $command;
}

/**
 * `$count` models with an English translation; the first `$withItalian` of them also have an Italian one.
 */
function streamsMissingSeed(int $count, int $withItalian = 0): void
{
    Schema::create('test_translatable_missing', function ($table): void {
        $table->id();
        $table->timestamps();
    });
    Schema::create('translation_stub', function ($table): void {
        $table->id();
        $table->unsignedBigInteger('translatable_missing_test_model_id');
        $table->string('locale');
        $table->timestamps();
    });

    $connection = (new TranslatableMissingTestModel)->getConnection();

    foreach (array_chunk(range(1, $count), 500) as $ids) {
        $connection->table('test_translatable_missing')->insert(array_map(static fn (int $id): array => ['id' => $id], $ids));
        $connection->table('translation_stub')->insert(array_map(static fn (int $id): array => ['translatable_missing_test_model_id' => $id, 'locale' => 'en'], $ids));
    }

    if ($withItalian > 0) {
        $connection->table('translation_stub')->insert(array_map(static fn (int $id): array => ['translatable_missing_test_model_id' => $id, 'locale' => 'it'], range(1, $withItalian)));
    }
}

beforeEach(function (): void {
    config()->set('app.locale', 'en');
});

it('dispatches 5,000 jobs without accumulating the models, one chunk at a time', function (): void {
    streamsMissingSeed(5000);
    $connection = (new TranslatableMissingTestModel)->getConnection();
    $connection->enableQueryLog();
    $dispatcher = new CountingBusDispatcher(app(), static fn (): int => count($connection->getQueryLog()));
    app()->instance(Dispatcher::class, $dispatcher);
    Bus::clearResolvedInstance(Dispatcher::class);

    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_peak_usage(true);

    $tester = new CommandTester(streamsMissingCommand());
    $tester->execute(['model' => 'TranslatableMissingTestModel', '--locale' => 'it']);

    $delta = memory_get_peak_usage(true) - $before;
    $connection->flushQueryLog();

    expect($tester->getStatusCode())->toBe(TranslateMissingCommand::SUCCESS)
        ->and($dispatcher->dispatched)->toBe(5000)
        ->and($delta)->toBeLessThan(32 * 1024 * 1024)
        ->and($dispatcher->queriesAtFirstDispatch)->toBeLessThan(6);
});

it('dispatches a model once, for the locales it is missing', function (): void {
    streamsMissingSeed(3, withItalian: 1);
    Queue::fake();
    config()->set('core.locales.available', ['en', 'it', 'fr']);

    $tester = new CommandTester(streamsMissingCommand());
    $tester->execute(['model' => 'TranslatableMissingTestModel']);

    Queue::assertPushed(TranslateModelJob::class, 3);
});
