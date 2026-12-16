<?php

namespace App\Services\AI;

class FollowUpQuestionResolver
{
    public function __construct(private QuestionIntentService $intents) {}

    /** @return array{question: string, state: array<string, mixed>} */
    public function resolve(string $question, array $previous): array
    {
        $question = preg_replace('/\bseorang\b/iu', '1 orang', $question);
        $original = $this->intents->analyze($question)->internal();
        if (($previous['topic'] ?? null) === 'pricing' && ($original['parameters']['occupants'] !== null || $original['parameters']['rental_duration_months'] !== null || preg_match('/total|slot cukup/iu', $question)) && preg_match('/^(?:kalau|what about|and for|berapa total|ada slot cukup|dua orang|\d+ (?:orang|pax)|saya)/iu', trim($question))) {
            $question = 'rent '.$question;
        }
        $analysis = $this->intents->analyze($question)->internal();
        if ($analysis['out_of_scope'] || array_diff($analysis['clarification_reasons'], ['specify_property_question']) !== []) {
            return ['question' => $question, 'state' => []];
        }
        $pricing = in_array('pricing', $analysis['intents'], true);
        $continuation = preg_match('/^(?:rent )?(?:kalau|what about|and for|berapa total|ada slot cukup|dua orang|\d+ (?:orang|pax)|saya)/iu', trim($question));
        $numeric = $analysis['parameters']['occupants'] !== null || $analysis['parameters']['rental_duration_months'] !== null;
        $previousPricing = ($previous['topic'] ?? null) === 'pricing';
        if (! $analysis['out_of_scope'] && $previousPricing && $continuation && ($numeric || preg_match('/total|slot cukup/iu', $question))) {
            $pricing = true;
        }
        $state = ['topic' => $pricing ? 'pricing' : null, 'occupants' => null, 'duration' => null,
            'categories' => $analysis['facility_categories'], 'fields' => $analysis['requested_fields'],
            'language' => preg_match('/\b(berapa|kalau|orang|bulan|saya|sewa|ada)\b/iu', $question) ? 'ms' : ($previous['language'] ?? 'en'), 'pending' => false];
        if ($pricing && ! $analysis['out_of_scope']) {
            $state['occupants'] = $analysis['parameters']['occupants'] ?? ($previousPricing && $continuation ? ($previous['occupants'] ?? null) : null);
            $state['duration'] = $analysis['parameters']['rental_duration_months'] ?? ($previousPricing && $continuation ? ($previous['duration'] ?? null) : null);
            $state['pending'] = $state['occupants'] === null && (bool) preg_match('/\b(kami|us|we)\b/iu', $question);
            if (! $analysis['clarification_required'] || $numeric) {
                if ($continuation) {
                    $question .= ($analysis['parameters']['occupants'] === null && $state['occupants'] !== null ? ' for '.$state['occupants'].' pax' : '').($analysis['parameters']['rental_duration_months'] === null && $state['duration'] !== null ? ' for '.$state['duration'].' months' : '');
                }
            }
        }

        return ['question' => $question, 'state' => $state];
    }
}
