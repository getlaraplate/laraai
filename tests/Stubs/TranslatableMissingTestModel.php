<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Override;

class TranslatableMissingTestModel extends Model implements ITranslatableModel
{
    use HasFactory;
    use HasTranslations;

    #[Override]
    protected $table = 'test_translatable_missing';

    public function getTable(): string
    {
        return 'test_translatable_missing';
    }
}
