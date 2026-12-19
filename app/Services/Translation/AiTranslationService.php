<?php

declare(strict_types=1);

namespace Laraplate\AI\Services\Translation;

use Closure;
use Exception;
use Illuminate\Support\Facades\Log;
use Laraplate\AI\Ai\Agents\ChatAgent;
use Laraplate\AI\Enums\AiModelFeature;

final readonly class AiTranslationService implements TranslationServiceInterface
{
    private const string SYSTEM_PROMPT = 'You are a professional translator. Translate the provided text accurately while preserving formatting, tone, and meaning. Return ONLY the translation, without any explanations or additional text.';

    public function __construct(
        private ?Closure $chatAgentFactory = null,
        private ?string $provider = null,
        private ?string $model = null,
    ) {}

    public function translate(string $text, string $from_locale, string $to_locale): string
    {
        if ($text === '' || $text === '0') {
            return $text;
        }

        try {
            return $this->makeChatAgent()->ask("Translate the following text from {$from_locale} to {$to_locale}:\n\n{$text}");
        } catch (Exception $e) {
            Log::error('AI translation error', [
                'error' => $e->getMessage(),
                'provider' => $this->provider,
                'from' => $from_locale,
                'to' => $to_locale,
            ]);

            throw $e;
        }
    }

    /**
     * One request for the whole batch: the texts go as a JSON list and the model answers a JSON list of the same
     * size. An answer that is not one (a model that ignored the format) is not trusted: each text is then
     * translated on its own, as before.
     */
    public function translateBatch(array $texts, string $from_locale, string $to_locale): array
    {
        $texts = array_values($texts);
        $translatable = array_values(array_filter($texts, static fn (string $text): bool => $text !== '' && $text !== '0'));

        if (count($translatable) < 2) {
            return array_map(fn (string $text): string => $this->translate($text, $from_locale, $to_locale), $texts);
        }

        $answered = $this->translateList($translatable, $from_locale, $to_locale);
        $translations = [];
        $next = 0;

        foreach ($texts as $text) {
            if ($text === '' || $text === '0') {
                $translations[] = $text;

                continue;
            }

            $translations[] = $answered[$next++] ?? $this->translate($text, $from_locale, $to_locale);
        }

        return $translations;
    }

    /**
     * @param  list<string>  $texts
     * @return list<string>|null the translations in order, or null when the answer is not a list of strings of the same size
     */
    private function translateList(array $texts, string $from_locale, string $to_locale): ?array
    {
        $prompt = "Translate each string of the following JSON list from {$from_locale} to {$to_locale}. "
            . 'Answer ONLY a JSON list of strings with exactly the same number of items, in the same order, without any other text.'
            . "\n\n" . json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            $answer = $this->makeChatAgent()->ask($prompt);
        } catch (Exception $e) {
            Log::error('AI translation error', [
                'error' => $e->getMessage(),
                'provider' => $this->provider,
                'from' => $from_locale,
                'to' => $to_locale,
            ]);

            throw $e;
        }

        $answer = mb_trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', mb_trim($answer)));
        $decoded = json_decode($answer, true);

        if (! is_array($decoded) || ! array_is_list($decoded) || count($decoded) !== count($texts)) {
            return null;
        }

        foreach ($decoded as $item) {
            if (! is_string($item)) {
                return null;
            }
        }

        return $decoded;
    }

    private function makeChatAgent(): ChatAgent
    {
        if ($this->chatAgentFactory instanceof Closure) {
            return ($this->chatAgentFactory)($this->provider);
        }

        if ($this->provider === null) {
            return ChatAgent::forFeature(AiModelFeature::Translation, self::SYSTEM_PROMPT);
        }

        return ChatAgent::make(
            providerName: $this->provider,
            systemPrompt: self::SYSTEM_PROMPT,
            model: $this->model,
        );
    }
}
