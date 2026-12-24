<?php

declare(strict_types=1);

namespace Laraplate\AI\Listeners;

use Laraplate\AI\Jobs\TranslateModelJob;
use Laraplate\AI\Services\TranslationGate;
use Laraplate\Core\Events\ModificationApproved;

final readonly class HandleModificationApprovedTranslationListener
{
    public function __construct(private TranslationGate $gate) {}

    public function handle(ModificationApproved $event): void
    {
        $modifiable = $event->modifiable;

        if (! $this->gate->allows($modifiable)) {
            return;
        }

        dispatch(new TranslateModelJob($modifiable));
    }
}
