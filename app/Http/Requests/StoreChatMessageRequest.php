<?php

namespace App\Http\Requests;

use App\Services\ApplicationConversationService;
use App\Services\ChatMessageService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreChatMessageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $thread = app(ApplicationConversationService::class)->forParticipant($this->user())->findOrFail((int) $this->route('thread'));
        Gate::authorize('view', $thread);

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ChatMessageService::rules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['message.required' => 'Please enter a message.', 'message.regex' => 'Please enter a message containing visible text.',
            'message.not_regex' => 'The message contains unsupported control characters.'];
    }

    protected function getRedirectUrl(): string
    {
        return route($this->user()->role.'.conversations.show', $this->route('thread'));
    }
}
