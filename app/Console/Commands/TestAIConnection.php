<?php

namespace App\Console\Commands;

use App\Exceptions\LLMException;
use App\Services\AI\LLMService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:test')]
#[Description('Make one local-only DeepSeek connection diagnostic request (may incur provider charges)')]
class TestAIConnection extends Command
{
    public function handle(LLMService $llm): int
    {
        if (! app()->environment('local')) {
            $this->error('ai:test is restricted to the local development environment. No request was sent.');

            return self::FAILURE;
        }

        $this->line('LLM provider: '.(config('llm.provider') === 'deepseek' ? 'deepseek' : '[invalid configuration]'));
        $model = config('llm.model');
        $this->line('Configured model: '.(in_array($model, LLMService::MODELS, true) ? $model : '[unsupported model]'));
        try {
            $result = $llm->chat([['role' => 'user', 'content' => 'Reply with exactly: ASK AI CONNECTION SUCCESSFUL']]);
        } catch (LLMException $exception) {
            $this->error('Connection failed ['.$exception->classification.']: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Response duration: '.$result['duration_ms'].' ms');
        foreach (['input_tokens', 'output_tokens', 'total_tokens'] as $type) {
            $this->line($type.': '.($result['usage'][$type] ?? 'Not supplied'));
        }
        if ($result['text'] !== 'ASK AI CONNECTION SUCCESSFUL') {
            $this->error('Connection returned an unexpected diagnostic answer. Response omitted; no retry was made.');

            return self::FAILURE;
        }
        $this->info('Connection successful');
        $this->line('AI response: '.$result['text']);

        return self::SUCCESS;
    }
}
