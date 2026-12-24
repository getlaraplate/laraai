<?php

declare(strict_types=1);

namespace Laraplate\AI\Services;

use function ai_config_bool;
use function ai_config_int;

use Closure;
use DateTimeInterface;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Enums\AiModelFeature;
use Laraplate\AI\Models\ContextualSuggestion;
use Laraplate\Core\Models\User;

/**
 * Service for generating contextual AI suggestions based on UI context.
 * Features rate limiting and caching to prevent excessive API calls.
 */
final readonly class ContextualSuggestionService
{
    private const string RATE_LIMIT_KEY_PREFIX = 'ai:suggestion:rate:';

    private const string CACHE_KEY_PREFIX = 'ai:suggestion:cache:';

    private const string SUGGESTION_SYSTEM_PROMPT = <<<'PROMPT'
You are a helpful assistant providing brief, actionable suggestions based on the user's current context.
Keep suggestions concise (1-2 sentences), relevant, and helpful.
Focus on improving productivity or highlighting useful features.
Respond in the same language as the context.
PROMPT;

    public function __construct(
        private ?Closure $chatAgentFactory = null,
    ) {}

    /**
     * Generate a contextual suggestion for a user.
     * Returns null if rate limited or suggestions disabled.
     *
     * @param  array<string, mixed>  $context
     */
    public function generateSuggestion(User $user, array $context): ?ContextualSuggestion
    {
        if (! ai_config_bool('ai.features.contextual_suggestions.enabled', false)) {
            return null;
        }

        if ($this->isRateLimited($user)) {
            return null;
        }

        $cache_key = $this->getCacheKey($user, $context);
        $cached_suggestion = Cache::get($cache_key);

        if (is_string($cached_suggestion) && $cached_suggestion !== '') {
            return $this->createSuggestionRecord($user, $context, $cached_suggestion);
        }

        // The cooldown starts before the provider call: a failing provider is not retried on every request.
        $this->updateRateLimit($user);

        try {
            $suggestion = $this->generateSuggestionText($context);

            if ($suggestion === null || $suggestion === '') {
                return null;
            }

            $cache_ttl = ai_config_int('ai.features.contextual_suggestions.cache_ttl', 3600);
            Cache::put($cache_key, $suggestion, $cache_ttl);

            return $this->createSuggestionRecord($user, $context, $suggestion);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Get pending (not dismissed) suggestions for a user.
     *
     * @return Collection<int, ContextualSuggestion>
     */
    public function getPendingSuggestions(User $user, int $limit = 5): Collection
    {
        return ContextualSuggestion::query()->forUser($this->resolveUserId($user))
            ->notDismissed()
            ->recent(60)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Dismiss a suggestion.
     */
    public function dismissSuggestion(ContextualSuggestion $suggestion): void
    {
        $suggestion->dismiss();
    }

    private function isRateLimited(User $user): bool
    {
        $key = self::RATE_LIMIT_KEY_PREFIX . $user->id;
        $last_suggestion_at = Cache::get($key);

        if (! $last_suggestion_at instanceof DateTimeInterface) {
            return false;
        }

        $cooldown_minutes = ai_config_int('ai.features.contextual_suggestions.cooldown_minutes', 5);

        return $cooldown_minutes > Date::instance($last_suggestion_at)->diffInMinutes(now());
    }

    private function updateRateLimit(User $user): void
    {
        $key = self::RATE_LIMIT_KEY_PREFIX . $user->id;
        $cooldown_minutes = ai_config_int('ai.features.contextual_suggestions.cooldown_minutes', 5);
        Cache::put($key, now(), $cooldown_minutes * 60);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function getCacheKey(User $user, array $context): string
    {
        $context_hash = md5(json_encode($context, JSON_THROW_ON_ERROR));

        return self::CACHE_KEY_PREFIX . $user->id . ':' . $context_hash;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function generateSuggestionText(array $context): ?string
    {
        $text = $this->makeChatAgent()->ask($this->buildPromptFromContext($context));

        return $text !== '' ? $text : null;
    }

    private function makeChatAgent(): ChatAgent
    {
        if ($this->chatAgentFactory instanceof Closure) {
            return ($this->chatAgentFactory)();
        }

        return ChatAgent::forFeature(AiModelFeature::ContextualSuggestions, self::SUGGESTION_SYSTEM_PROMPT);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildPromptFromContext(array $context): string
    {
        $parts = [];

        if (isset($context['page']) && is_string($context['page'])) {
            $parts[] = "Current page: {$context['page']}";
        }

        if (isset($context['action']) && is_string($context['action'])) {
            $parts[] = "Current action: {$context['action']}";
        }

        if (isset($context['data'])) {
            $data_summary = is_array($context['data'])
                ? json_encode($context['data'], JSON_THROW_ON_ERROR)
                : (is_scalar($context['data']) ? (string) $context['data'] : '');
            $parts[] = "Context data: {$data_summary}";
        }

        if ($parts === []) {
            return 'Provide a helpful general suggestion for the user.';
        }

        return implode("\n", $parts) . "\n\nProvide a brief, helpful suggestion.";
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function createSuggestionRecord(User $user, array $context, string $suggestion): ContextualSuggestion
    {
        return ContextualSuggestion::query()->create([
            'user_id' => $user->id,
            'context' => ContextualSuggestion::retainedContext($context),
            'suggestion' => $suggestion,
        ]);
    }

    private function resolveUserId(User $user): int
    {
        $user_id = $user->getKey();

        if (is_int($user_id)) {
            return $user_id;
        }

        if (is_string($user_id) && is_numeric($user_id)) {
            return (int) $user_id;
        }

        return 0;
    }
}
