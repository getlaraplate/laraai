<?php

declare(strict_types=1);

namespace Laraplate\AI\Ai\Agents;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laraplate\AI\Ai\Providers\AiModelChoice;
use Laraplate\AI\Ai\Providers\ProviderFactory;
use Laraplate\AI\Enums\AiModelFeature;
use Laraplate\AI\Exceptions\AssistancePolicyViolationException;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use Override;
use Throwable;

/**
 * General-purpose chat agent powered by NeuronAI.
 * Supports multi-provider configuration via ProviderFactory.
 *
 * @method static static make(?string $providerName = null, ?string $systemPrompt = null, ?string $model = null, ?int $maxOutputTokens = null, ?float $timeout = null, ?float $temperature = null, ?string $threadId = null)
 */
class ChatAgent extends Agent
{
    public function __construct(
        protected ?string $providerName = null,
        protected ?string $systemPrompt = null,
        protected ?string $model = null,
        protected ?int $maxOutputTokens = null,
        protected ?float $timeout = null,
        protected ?float $temperature = null,
        ?string $threadId = null,
    ) {
        // Neuron runs nothing without a thread id. A durable run names its own (an assistant turn); any other call
        // keeps nothing after it ends, so it gets a throwaway one.
        parent::__construct(workflowId: $threadId ?? (string) Str::uuid7());
    }

    /**
     * An agent on the provider and model chosen in Settings for this feature, limited to
     * `$maxOutputTokens` of output when given.
     */
    public static function forFeature(AiModelFeature $feature, ?string $systemPrompt = null, ?int $maxOutputTokens = null, ?string $threadId = null): static
    {
        $choice = AiModelChoice::forFeature($feature);

        return static::make($choice->provider, $systemPrompt, $choice->model, $maxOutputTokens, threadId: $threadId);
    }

    /**
     * The answer to a prompt as plain text, trimmed: for the one-shot calls that want a string and
     * nothing else (a summary, a translation, a rewritten note).
     */
    public function ask(string $prompt): string
    {
        return mb_trim($this->chat(new UserMessage($prompt))->getMessage()?->getContent() ?? '');
    }

    /**
     * Caps the seconds one call to the model may take, for a caller that would rather degrade than wait.
     */
    public function withTimeout(float $seconds): static
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Sets the sampling temperature of every call to the model, for a caller that wants the same answer
     * to the same question (0 for a judgement).
     */
    public function withTemperature(float $temperature): static
    {
        $this->temperature = $temperature;

        return $this;
    }

    /**
     * A tool that fails does not end the turn: the model gets a fixed message as the tool's result and
     * can try again or answer without it. The message never carries the exception's text, which can name
     * a parameter, a class or a record. A policy violation is not a failure of the tool and is not
     * handled here: it ends the turn as it always did.
     *
     * @return (callable(Throwable, ToolCall): (string|ToolOutput|null))|null
     */
    #[Override]
    protected function resolveToolErrorHandler(): ?callable
    {
        return $this->toolErrorHandler ?? static function (Throwable $exception, ToolCall $call): string {
            if ($exception instanceof AssistancePolicyViolationException) {
                throw $exception;
            }

            Log::warning('Assistant tool call failed', ['tool' => $call->getName(), 'exception' => $exception::class]);

            return $exception instanceof ToolRunsExceededException
                ? 'This tool has been called too many times in this conversation turn. Answer with what you already have.'
                : 'The tool call failed. Check the arguments against the tool definition and try once more, or answer without it.';
        };
    }

    protected function provider(): AIProviderInterface
    {
        return ProviderFactory::make($this->providerName, $this->model, $this->maxOutputTokens, $this->timeout, $this->temperature);
    }

    /**
     * The instructions, marked for the provider's prompt cache: a provider without one ignores the mark.
     */
    #[Override]
    protected function instructions(): SystemMessage
    {
        return new SystemMessage($this->systemPrompt ?? 'You are a helpful AI assistant.')->cache();
    }
}
