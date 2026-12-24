<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Unit;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Models\Concerns\HasTranslations;

class TranslatableModelStub extends Model implements ITranslatableModel
{
    use HasFactory;
    use HasTranslations;

    protected bool $auto_translate_enabled = true;

    public function getTable(): string
    {
        return 'test_translatable';
    }
}
