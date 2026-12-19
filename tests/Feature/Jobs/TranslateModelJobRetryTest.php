<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\AI\Jobs\TranslateModelJob;

beforeEach(function (): void {
    $model = Mockery::mock(Model::class)->makePartial();
    $model->id = 1;
    $model->shouldReceive('getTable')->andReturn('test');

    $this->job = new TranslateModelJob($model, [], false);
});

it('retries until a time bound instead of a tries count', function (): void {
    expect((new ReflectionClass(TranslateModelJob::class))->hasProperty('tries'))->toBeFalse()
        ->and($this->job->maxExceptions)->toBe(3)
        ->and($this->job->retryUntil()->getTimestamp())->toBeGreaterThanOrEqual(now()->addMinutes(1439)->getTimestamp());
});

it('releases a throttled job without running it', function (): void {
    RateLimiter::for('translations', fn (): Limit => Limit::perMinute(0));
    RateLimiter::hit(md5('translations'), 60);

    $queue_job = Mockery::mock(Job::class);
    $queue_job->shouldReceive('release')->once();
    $this->job->job = $queue_job;

    $next = Mockery::spy(fn (object $job): null => null);

    $middleware = $this->job->middleware()[0];
    expect($middleware)->toBeInstanceOf(RateLimited::class);

    $middleware->handle($this->job, $next);

    $next->shouldNotHaveBeenCalled();
});
