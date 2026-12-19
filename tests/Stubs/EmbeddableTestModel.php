<?php

declare(strict_types=1);

namespace Laraplate\AI\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Search\Traits\Searchable;
use Override;

/**
 * Minimal searchable + embeddable model for exercising the embeddings repair
 * command against a real table without depending on a production model.
 */
class EmbeddableTestModel extends Model implements ISearchableModel
{
    use Searchable;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * No soft deletes, so `toSearchableArray()` adds no `is_deleted` field.
     */
    protected bool $softDeletesEnabled = false;

    /**
     * @var list<string>
     */
    protected array $embed = ['title'];

    #[Override]
    protected $table = 'embeddable_test_models';

    #[Override]
    public function getTable(): string
    {
        return 'embeddable_test_models';
    }
}
