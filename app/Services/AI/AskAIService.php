<?php

namespace App\Services\AI;

use App\Exceptions\LLMException;
use App\Models\User;

class AskAIService
{
    public function __construct(private RelevantDataRetrievalService $retrieval, private PromptBuilderService $prompts, private LLMService $llm) {}

    /**
     * Return only public display data; provider payloads and prepared messages remain request-scoped.
     *
     * @return array{success: bool, strategy: string, marketplace_answer: ?string, marketplace_sources: array, google_grounding: array, message: ?string, errors: list<string>}
     */
    public function answer(int $propertyId, #[\SensitiveParameter] string $question, ?User $actor = null): array
    {
        $retrieved = $this->retrieval->retrieve($propertyId, $question, $actor, true);
        $prepared = $this->prompts->prepare($retrieved, $question);
        $meta = $prepared->metadata();
        $ms = $meta['response_language'] === 'ms';
        $unavailable = $ms ? 'Pembantu AI tidak tersedia buat sementara. Sila cuba lagi kemudian.' : 'The AI assistant is temporarily unavailable. Please try again later.';
        $answer = null;
        $errors = [];
        $sources = [];
        $google = [];
        if ($prepared->messagesForLLM() !== []) {
            try {
                $response = $this->llm->chat($prepared->messagesForLLM());
                $text = $response['text'];
                $payload = json_decode($prepared->messagesForLLM()[1]['content'], true)['context'];
                if ($this->hasConfirmedContradiction($text, $payload['data'])) {
                    $errors[] = $ms ? 'Jawapan tidak dapat disahkan. Sila semak maklumat listing.' : 'A reliable answer could not be verified. Please check the listing details.';
                } else {
                    $answer = $text;
                    $sources = $prepared->diagnostic()['supporting_sources'];
                }
            } catch (LLMException) {
                $errors[] = $unavailable;
            }
        }
        foreach ($prepared->restrictedGrounding() as $category => $context) {
            $content = $context->restrictedContent();
            if ($content['status'] === 'available' && is_string($content['summary']) && $content['places'] !== []) {
                $google[] = ['category' => $category, 'summary' => $content['summary'], 'sources' => array_map(fn ($place, $index) => ['index' => $index, 'place_url' => $place['googleMapsLinks']['placeUrl'], 'attribution' => $place['attribution']], $content['places'], array_keys($content['places']))];
            }
        }
        if ($meta['unavailable_google_components'] !== [] || ($meta['google_components'] !== [] && $google === [])) {
            $errors[] = $ms ? 'Maklumat lokasi tidak tersedia. Ini tidak bermaksud tiada kemudahan berdekatan.' : 'Location information is unavailable. This does not mean there are no nearby facilities.';
        }
        $notice = match ($meta['response_strategy']) {
            'clarification_required' => $ms ? 'Sila jelaskan soalan, bilangan penghuni atau kategori kemudahan yang diperlukan.' : 'Please clarify the question, occupant count or facility categories required.',
            'out_of_scope' => $ms ? 'Saya hanya membantu soalan awam mengenai property ini.' : 'I can help with public information about this property only.',
            'insufficient_information' => $ms ? 'Maklumat yang dibenarkan belum mencukupi untuk menjawab soalan ini.' : 'There is insufficient permitted information to answer this question.',
            default => null
        };

        return ['success' => $answer !== null || $google !== [] || $notice !== null, 'strategy' => $meta['response_strategy'], 'marketplace_answer' => $answer, 'marketplace_sources' => $sources, 'google_grounding' => $google, 'message' => $notice, 'errors' => array_values(array_unique($errors))];
    }

    /** @param array<string, mixed> $data */
    private function hasConfirmedContradiction(#[\SensitiveParameter] string $text, array $data): bool
    {
        $quote = $data['rental_estimate'] ?? [];
        if (preg_match_all('/(?:RM|MYR)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu', $text, $matches)) {
            $allowed = array_filter([$data['pricing']['base_monthly_rent'] ?? null, $quote['monthly_rent'] ?? null, $quote['total_contractual_rent'] ?? null], fn ($v) => $v !== null);
            foreach ($matches[1] as $amount) {
                $parts = explode('.', str_replace(',', '', $amount));
                $normalized = ltrim($parts[0], '0');
                $normalized = ($normalized === '' ? '0' : $normalized).'.'.str_pad($parts[1] ?? '', 2, '0');
                if (! in_array($normalized, $allowed, true)) {
                    return true;
                }
            }
        }
        if (($quote['capacity_sufficient'] ?? null) === false && ! preg_match('/insufficient|not enough|only|not available|cannot|can.t|tidak cukup|tak cukup|hanya|tidak tersedia|tidak boleh/iu', $text)) {
            return true;
        }
        if (($quote['capacity_sufficient'] ?? null) === false && preg_match('/(?:\d+|one|two|three|four|five|six|seven|eight|nine|ten|seorang|dua|tiga|empat|lima|enam)\s+(?:occupants?|people|pax|orang).{0,25}(?:can apply|boleh mohon)|can accommodate|(?<!in)sufficient slots/iu', $text)) {
            return true;
        }
        if (($quote['duration_eligible'] ?? null) === false && ! preg_match('/minimum|below|shorter|kurang|tempoh/iu', $text)) {
            return true;
        }
        if (preg_match('/(?:USD|EUR|\$)\s*\d/iu', $text)) {
            return true;
        }
        foreach (['pets_allowed' => ['pets? (?:are )?allowed', 'pets? (?:are )?not allowed'], 'smoking_allowed' => ['smoking (?:is )?allowed', 'smoking (?:is )?not allowed']] as $field => $patterns) {
            $rule = $data['rules'][$field] ?? null;
            if (array_key_exists($field, $data['rules'] ?? []) && (($rule !== true && preg_match('/\b'.$patterns[0].'\b/iu', $text)) || ($rule !== false && preg_match('/\b'.$patterns[1].'\b/iu', $text)))) {
                return true;
            }
        }
        if (isset($data['liveability']) && preg_match('/(?:liveability|livability|skor)\s*(?:score)?\s*(?:is|:|ialah)?\s*\d/iu', $text)) {
            return true;
        }

        return false;
    }
}
