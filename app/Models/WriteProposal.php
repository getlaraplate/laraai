<?php

declare(strict_types=1);

namespace Laraplate\AI\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\AI\Database\Factories\WriteProposalFactory;
use Laraplate\AI\Enums\AITables;
use Laraplate\AI\Enums\WriteProposalStatus;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Models\User;
use Laraplate\Core\Overrides\Model;
use Override;

/**
 * A write the in-app assistant proposed on behalf of a person. It changes nothing by itself: the person
 * confirms it through an authenticated action, and only then is `payload` applied, as that person.
 *
 * @property int $id
 * @property int $user_id
 * @property int $conversation_id
 * @property string $tool
 * @property string $module
 * @property string $entity
 * @property string $operation
 * @property array<string, mixed> $payload
 * @property array<string, mixed> $summary
 * @property bool $requires_approval
 * @property string|null $turn_id
 * @property string|null $tool_call_id
 * @property WriteProposalStatus $status
 * @property array<string, mixed>|null $outcome
 * @property \Carbon\CarbonImmutable $expires_at
 * @property \Carbon\CarbonImmutable|null $resolved_at
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
final class WriteProposal extends Model implements IsPartOfParent
{
    /**
     * An audit record of what the assistant asked for: never soft deleted.
     */
    protected bool $softDeletesEnabled = false;

    /**
     * @var string
     */
    #[Override]
    protected $table = AITables::WriteProposals->value;

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'user_id',
        'conversation_id',
        'turn_id',
        'tool',
        'tool_call_id',
        'module',
        'entity',
        'operation',
        'payload',
        'summary',
        'requires_approval',
        'status',
        'outcome',
        'expires_at',
        'resolved_at',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'conversation';
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * The turn whose run waits for the decision on this proposal; null for a proposal made before turns
     * were durable.
     *
     * @return BelongsTo<AssistantTurn, $this>
     */
    public function turn(): BelongsTo
    {
        return $this->belongsTo(AssistantTurn::class, 'turn_id');
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    protected static function newFactory(): WriteProposalFactory
    {
        return WriteProposalFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'summary' => 'array',
            'outcome' => 'array',
            'requires_approval' => 'boolean',
            'status' => WriteProposalStatus::class,
            'expires_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
