<?php

declare(strict_types=1);

namespace Laraplate\AI\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Laraplate\AI\Enums\AssistantMode;
use Laraplate\AI\Services\Assistance\AssistantControlPlaneData;

class SendMessageRequest extends FormRequest
{
    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string'],
            'mode' => ['nullable', 'in:chat,analysis'],
            'context' => [
                'nullable',
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value) && AssistantControlPlaneData::containsForbiddenKey($value)) {
                        $fail('The context contains a prohibited assistant control field.');
                    }
                },
            ],
            'profile' => ['prohibited'],
            'user_id' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'permissions' => ['prohibited'],
            'roles' => ['prohibited'],
            'tools' => ['prohibited'],
            'system_message' => ['prohibited'],
            'system_prompt' => ['prohibited'],
        ];
    }

    /**
     * How the assistant answers the message: `chat` unless the client asked for `analysis`.
     */
    public function assistantMode(): AssistantMode
    {
        $mode = $this->validated('mode');

        return is_string($mode) ? (AssistantMode::tryFrom($mode) ?? AssistantMode::Chat) : AssistantMode::Chat;
    }

    // /**
    //  * Determine if the user is authorized to make this request.
    //  */
    // public function authorize(): bool
    // {
    //     return true;
    // }
}
