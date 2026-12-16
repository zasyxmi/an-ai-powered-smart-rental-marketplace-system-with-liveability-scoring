<?php

namespace App\Services\AI;

class PromptBuilderService
{
    public function __construct(private ContextBuilderService $contexts) {}

    public function prepare(RelevantContext $retrieval, #[\SensitiveParameter] string $question): PreparedResponse
    {
        $context = $this->contexts->build($retrieval, $question);
        $payload = $context->forLLM();
        $metadata = $context->metadata();
        $limits = $this->contexts->limits();
        $version = config('ask-ai-prompt.version');
        $instructions = config('ask-ai-prompt.system_instructions');
        $language = config('ask-ai-prompt.language_instructions.'.$metadata['response_language']);
        $outputLimit = filter_var(config('llm.max_tokens'), FILTER_VALIDATE_INT);
        if (! is_string($version) || preg_match('/\A[a-z0-9-]{1,64}\z/', $version) !== 1 || ! is_string($instructions) || trim($instructions) === '' || ! is_string($language) || trim($language) === '') {
            throw new \LogicException('Ask AI prompt template configuration is invalid.');
        }
        if ($outputLimit === false || $outputLimit < 1 || $outputLimit > LLMService::MAX_OUTPUT_TOKENS) {
            throw new \LogicException('The existing LLM output token limit is invalid.');
        }
        $statuses = $metadata['grounding_status'];
        $planned = $metadata['planned_grounding_categories'];
        $usableGoogle = array_filter($statuses, fn ($status) => in_array($status['status'], ['available', 'no_results', 'planned_not_executed'], true));
        $unavailableGoogle = array_keys(array_filter($statuses, fn ($status) => in_array($status['status'], ['unavailable', 'partial'], true)));
        $googleNeeded = $planned !== [] || $statuses !== [];
        $marketplace = $metadata['has_marketplace_evidence'] && $payload['request']['marketplace_intents'] !== [];
        $strategy = match (true) {
            $metadata['out_of_scope'] => 'out_of_scope',
            $metadata['clarification_required'] => 'clarification_required',
            $metadata['blocking_issue'] !== null => $usableGoogle !== [] ? 'google_grounded_response' : 'insufficient_information',
            $marketplace && $googleNeeded && $usableGoogle !== [] => 'combined_response',
            $marketplace => 'marketplace_generation',
            $googleNeeded && $usableGoogle !== [] => 'google_grounded_response',
            default => 'insufficient_information',
        };
        $messages = [];
        $size = ['content_bytes' => 0, 'estimated_input_tokens' => 0, 'estimation_method' => 'one_token_per_utf8_byte_plus_16_framing_tokens_per_message', 'estimated_not_provider_usage' => true, 'actual_provider_usage' => null];
        if (in_array($strategy, ['marketplace_generation', 'combined_response'], true)) {
            $messages = [
                ['role' => 'system', 'content' => $instructions."\n".$language],
                ['role' => 'user', 'content' => json_encode(['kind' => 'authorized_marketplace_evidence', 'prompt_version' => $version, 'context' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
            ];
            $bytes = array_sum(array_map(fn ($message) => strlen($message['content']), $messages));
            $estimated = $bytes + 16 * count($messages);
            $size['content_bytes'] = $bytes;
            $size['estimated_input_tokens'] = $estimated;
            $tooLarge = count($messages) > LLMService::MAX_MESSAGES || $bytes > $limits['max_total_message_bytes'] || $estimated > $limits['max_estimated_input_tokens'];
            foreach ($messages as $message) {
                $tooLarge = $tooLarge || strlen($message['content']) > $limits['max_message_bytes'];
            }
            if ($tooLarge) {
                $metadata['blocking_issue'] = 'generated_message_size_limit';
                $strategy = $usableGoogle !== [] ? 'google_grounded_response' : 'insufficient_information';
                $messages = [];
            }
        }
        $metadata['prompt_version'] = $version;
        $metadata['response_strategy'] = $strategy;
        $metadata['external_generation_required'] = $messages !== [];
        $metadata['prompt_size'] = $size;
        $metadata['configured_output_token_limit'] = $outputLimit;
        $metadata['marketplace_components'] = $payload['request']['marketplace_intents'];
        $metadata['google_components'] = $planned;
        $metadata['unavailable_google_components'] = $unavailableGoogle;
        $metadata['generation_requests_made'] = 0;
        $metadata['augmentation_external_requests_made'] = 0;
        $metadata['preparation_status'] = match (true) {
            in_array($strategy, ['out_of_scope', 'clarification_required'], true) => 'not_required',
            $metadata['blocking_issue'] !== null || $strategy === 'insufficient_information' => 'blocked',
            $unavailableGoogle !== [] || $metadata['omitted_optional_fields'] !== [] || $metadata['missing_information'] !== [] => 'partial',
            array_filter($statuses, fn ($status) => $status['status'] === 'planned_not_executed') !== [] => 'planned',
            default => 'complete',
        };

        return new PreparedResponse($messages, $metadata, $payload['source_references'], $context->restrictedGrounding());
    }
}
