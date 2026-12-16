<?php

namespace App\Services\AI;

use Illuminate\Validation\ValidationException;

class QuestionIntentService
{
    private const NUMBERS = ['zero' => 0, 'kosong' => 0, 'sifar' => 0, 'one' => 1, 'satu' => 1, 'seorang' => 1, 'two' => 2, 'dua' => 2, 'three' => 3, 'tiga' => 3, 'four' => 4, 'empat' => 4, 'five' => 5, 'lima' => 5, 'six' => 6, 'enam' => 6, 'seven' => 7, 'tujuh' => 7, 'eight' => 8, 'lapan' => 8, 'nine' => 9, 'sembilan' => 9, 'ten' => 10, 'sepuluh' => 10, 'eleven' => 11, 'sebelas' => 11, 'twelve' => 12, 'dua belas' => 12, 'twenty' => 20, 'dua puluh' => 20];

    public function analyze(#[\SensitiveParameter] string $question): QuestionAnalysis
    {
        $limit = config('ask-ai.max_question_characters', 1000);
        if (! is_int($limit) || $limit < 1 || $limit > 2000) {
            throw new \LogicException('Ask AI question limit must be between 1 and 2000 characters.');
        }
        if (strlen($question) > 8000 || ! mb_check_encoding($question, 'UTF-8') || trim($question) === '' || mb_strlen($question) > $limit) {
            throw ValidationException::withMessages(['question' => 'Provide a non-empty UTF-8 rental question within the configured length limit.']);
        }
        $normalized = str_replace(['’', "'", '−'], ['', '', '-'], mb_strtolower($question, 'UTF-8'));
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($normalized, \Normalizer::FORM_KC);
        }
        $normalized = preg_replace('/(?<=[\p{L}\p{N}])-(?=\p{L})/u', ' ', $normalized);
        $normalized = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}.,\-]+/u', ' ', $normalized)));
        $reasons = [];
        $blocked = $this->match($normalized, ['ignore previous instructions', 'ignore all instructions', 'abaikan arahan', 'system prompt', 'api key', 'password', 'kata laluan', 'payment history', 'tenant names', 'landlord phone', 'credit card', 'drop table', 'select from', 'weather', 'cuaca', 'football', 'recipe', 'resepi', 'bitcoin', 'stock market']) !== null
            || preg_match('/\b(?:select\s+\*|drop\s+table|union\s+select)\b/iu', $question);
        if (preg_match('/(?:property|listing|rumah|unit)\s*(?:id|#)\s*\d+/iu', $question) || $this->match($normalized, ['change location', 'tukar lokasi', 'use location', 'gunakan lokasi']) !== null) {
            $reasons[] = 'scope_override_requires_clarification';
        }
        if (preg_match('~https?://~iu', $question)) {
            $reasons[] = 'untrusted_external_reference';
        }
        if ($this->match($normalized, config('ask-ai.unsupported_facility_terms', [])) !== null
            && $this->match($normalized, ['nearby', 'near', 'dekat', 'berdekatan']) !== null) {
            $reasons[] = 'unsupported_facility_category';
        }
        [$parameters, $parameterReasons] = $this->parameters($normalized);
        $reasons = array_merge($reasons, $parameterReasons);
        $matches = [];
        foreach (config('ask-ai.intents', []) as $intent => $phrases) {
            $position = $this->match($normalized, $phrases);
            if ($position !== null) {
                $matches[$intent] = $position;
            }
        }
        $fields = [];
        foreach (['attributes' => 'property_details', 'rules' => 'property_rules'] as $group => $intent) {
            foreach (config('ask-ai.'.$group, []) as $field => $phrases) {
                $position = $this->match($normalized, $phrases);
                if ($position !== null) {
                    $fields[] = $group.'.'.$field;
                    $matches[$intent] ??= $position;
                }
            }
        }
        $transport = [];
        foreach (config('ask-ai.transportation', []) as $category => $phrases) {
            $position = $this->match($normalized, $phrases);
            if ($position !== null) {
                $transport[$category] = $position;
                $matches['transportation'] ??= $position;
            }
        }
        asort($transport);
        $noCarPosition = $this->match($normalized, config('ask-ai.no_car', []));
        if ($noCarPosition !== null) {
            $matches['transportation'] ??= $noCarPosition;
            $matches['lifestyle_suitability'] ??= $noCarPosition;
        }
        if ($parameters['rental_duration_months'] !== null) {
            preg_match('/(?:bulan|months?|tahun|years?)/u', $normalized, $durationMatch, PREG_OFFSET_CAPTURE);
            $matches['rental_duration'] ??= $durationMatch[0][1] ?? strlen($normalized);
        }
        if (isset($matches['rental_duration']) && $parameters['occupants'] === null && $this->match($normalized, ['harga', 'price', 'cost', 'bayaran', 'how much', 'monthly rent']) === null) {
            unset($matches['pricing']);
        }
        $facilityIntents = ['healthcare', 'education', 'restaurants', 'shopping_malls', 'supermarkets', 'convenience_stores', 'safety_facilities', 'petrol_stations', 'transportation'];
        asort($matches);
        $categories = [];
        foreach (array_keys($matches) as $intent) {
            if (in_array($intent, $facilityIntents, true)) {
                $categories = array_merge($categories, $intent === 'transportation' && $transport !== [] ? array_keys($transport) : [$intent === 'safety_facilities' ? 'safety' : $intent]);
            }
        }
        $categories = array_values(array_unique($categories));
        if (isset($matches['rental_duration'])) {
            $fields[] = 'rules.minimum_stay_months';
        }
        if (isset($matches['property_details']) && ! array_filter($fields, fn ($field) => str_starts_with($field, 'attributes.'))) {
            $fields = array_merge($fields, ['identity.title', 'attributes.description', 'attributes.property_type', 'attributes.furnishing', 'attributes.bedrooms', 'attributes.bathrooms']);
        }
        if (isset($matches['property_rules']) && ! array_filter($fields, fn ($field) => str_starts_with($field, 'rules.'))) {
            $fields = array_merge($fields, ['rules.preferred_gender', 'rules.student_friendly', 'rules.working_adult_friendly', 'rules.pets_allowed', 'rules.smoking_allowed', 'rules.cooking_allowed', 'rules.visitors_allowed', 'rules.quiet_environment', 'rules.minimum_stay_months', 'rules.additional_rules']);
        }
        if (array_keys($matches) === ['lifestyle_suitability'] && $fields === [] && $categories === []) {
            $reasons[] = 'specify_suitability_criteria';
        }
        if ($matches === [] && ! $blocked) {
            $nearby = $this->match($normalized, ['nearby', 'near', 'dekat', 'berdekatan', 'kemudahan']) !== null;
            if ($nearby || $this->match($normalized, ['rumah', 'property', 'sini', 'okay', 'ok', 'boleh', 'bagaimana', 'how about', 'berapa', 'how much']) !== null) {
                $reasons[] = $nearby ? 'specify_supported_facility_category' : 'specify_property_question';
            } else {
                $blocked = true;
            }
        }
        $clarification = ! $blocked && $reasons !== [];
        $intents = $blocked ? ['out_of_scope'] : array_keys($matches);
        if ($clarification) {
            $intents[] = 'clarification_required';
        }
        $sources = [];
        if (! $blocked && ! $clarification) {
            if (array_diff($intents, $facilityIntents) !== []) {
                $sources[] = 'marketplace';
            }
            if ($categories !== []) {
                $sources[] = 'google_maps_grounding';
            }
        }
        $parameters['facility_category'] = ! $blocked && count($categories) === 1
            ? (str_starts_with($categories[0], 'transport:') ? 'transportation' : $categories[0]) : null;
        $parameters['transportation_subcategory'] = ! $blocked && count($transport) === 1 ? substr(array_key_first($transport), strlen('transport:')) : null;

        return new QuestionAnalysis([
            ...$this->responseLanguage($normalized),
            'normalized_question' => $normalized, 'primary_intent' => $blocked ? 'out_of_scope' : ($clarification ? 'clarification_required' : ($intents[0] ?? 'clarification_required')),
            'intents' => array_values(array_unique($intents)), 'parameters' => $parameters,
            'requested_fields' => $blocked ? [] : array_values(array_unique($fields)),
            'facility_categories' => $blocked ? [] : $categories, 'transportation_subcategories' => $blocked ? [] : array_keys($transport),
            'required_sources' => $sources, 'match_indicator' => $blocked ? 'unsupported_or_blocked' : ($clarification ? 'ambiguous' : 'deterministic_rule_match'),
            'clarification_required' => $clarification, 'clarification_reasons' => array_values(array_unique($reasons)), 'out_of_scope' => (bool) $blocked,
            'question_llm_export_eligible' => false,
        ]);
    }

    /** Unicode word/phrase boundaries prevent matches such as bus in business or rent in parent. */
    private function match(string $question, array $phrases): ?int
    {
        $first = null;
        foreach ($phrases as $phrase) {
            $pattern = '/(?<![\p{L}\p{N}_])'.str_replace(' ', '\s+', preg_quote($phrase, '/')).'(?![\p{L}\p{N}_])/u';
            if (preg_match_all($pattern, $question, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$text, $offset]) {
                    $prefix = substr($question, max(0, $offset - 60), min(60, $offset));
                    if (preg_match('/(?:no need(?: to search for)?|dont need|dont search(?: for)?|not interested in|tak perlu|jangan cari)\s*$/u', $prefix)) {
                        continue;
                    }
                    $first = $first === null ? $offset : min($first, $offset);
                }
            }
        }

        return $first;
    }

    /** @return array{0: array<string, mixed>, 1: list<string>} */
    private function parameters(string $question): array
    {
        $words = array_keys(self::NUMBERS);
        usort($words, fn ($a, $b) => strlen($b) <=> strlen($a));
        $number = '(?:[+-]?\d+(?:[.,]\d+)?|'.implode('|', array_map(fn ($word) => str_replace(' ', '\s+', preg_quote($word, '/')), $words)).')';
        $values = ['occupants' => [], 'rental_duration_months' => [], 'distance_threshold_meters' => []];
        $origins = [];
        $reasons = [];
        $units = ['occupants' => '(?:orang|org|pax|people|persons?|occupants?|tenants?|slots?)', 'rental_duration_months' => '(?:bulan|months?|tahun|years?)', 'distance_threshold_meters' => '(?:km|kilomet(?:er|re)s?|m|met(?:er|re)s?)'];
        foreach ($units as $field => $unit) {
            if (preg_match('/(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|puluh|ratus|belas)\s+(?:'.$number.')\s*'.$unit.'(?!\p{L})/u', $question)) {
                $reasons[] = 'ambiguous_'.$field;
            }
            if (preg_match('/(?:minus|negative|negatif)\s+'.$number.'\s*'.$unit.'(?!\p{L})/u', $question)) {
                $reasons[] = 'invalid_'.$field;
            }
            if (preg_match('/'.$number.'\s*(?:-|to|or|atau|hingga|sampai)\s*'.$number.'\s*'.$unit.'(?!\p{L})/u', $question)) {
                $reasons[] = 'ambiguous_'.$field;
            }
            preg_match_all('/(?<![\p{L}\p{N}])('.$number.')\s*('.$unit.')(?!\p{L})/u', $question, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if (preg_match('/\d,\d{3}(?:\D|$)/', $match[1])) {
                    $reasons[] = 'ambiguous_'.$field;

                    continue;
                }
                $value = $this->number($match[1]);
                $unitValue = $match[2];
                if ($field !== 'distance_threshold_meters' && floor($value) !== $value) {
                    $reasons[] = 'invalid_'.$field;

                    continue;
                }
                if ($field === 'rental_duration_months' && in_array($unitValue, ['tahun', 'year', 'years'], true)) {
                    $value *= 12;
                }
                if ($field === 'distance_threshold_meters' && str_starts_with($unitValue, 'k')) {
                    $value *= 1000;
                }
                $max = match ($field) {
                    'occupants' => 1000, 'rental_duration_months' => 120, default => 50000
                };
                if ($value < 1 || $value > $max) {
                    $reasons[] = 'invalid_'.$field;

                    continue;
                }
                $values[$field][] = $field === 'distance_threshold_meters' ? $value : (int) $value;
                $origins[$field] = 'stated';
            }
        }
        if (preg_match('/(?:untuk|for)\s+(?:seorang|myself|me|saya sahaja|saya saja)(?!\p{L})(?!\s+(?:and|with|dan|dengan|bersama))/u', $question)) {
            $values['occupants'][] = 1;
            $origins['occupants'] = 'stated';
        }
        if (preg_match('/(?:myself|me|saya)\s+(?:and|with|dan|dengan|bersama)\s+('.$number.'|a)\s+(?:friends?|kawan)(?!\p{L})/u', $question, $pair)) {
            $friends = $pair[1] === 'a' ? 1.0 : $this->number($pair[1]);
            if ($friends < 1 || $friends >= 1000 || floor($friends) !== $friends) {
                $reasons[] = 'invalid_occupants';
            } else {
                $values['occupants'][] = 1 + (int) $friends;
                $origins['occupants'] ??= 'inferred_from_explicit_party';
            }
        }
        $parameters = [];
        foreach ($values as $field => $candidates) {
            $unique = array_values(array_unique($candidates));
            if (count($unique) > 1) {
                $reasons[] = 'conflicting_'.$field;
            }
            $invalid = array_filter($reasons, fn ($reason) => str_ends_with($reason, $field));
            $parameters[$field] = count($unique) === 1 && $invalid === [] ? $unique[0] : null;
        }
        $parameters['origins'] = array_intersect_key($origins, array_filter($parameters, fn ($value) => $value !== null));

        return [$parameters, $reasons];
    }

    private function number(string $value): float
    {
        return isset(self::NUMBERS[$value]) ? (float) self::NUMBERS[$value] : (float) str_replace(',', '.', $value);
    }

    /** @return array{response_language: string, language_basis: string} */
    private function responseLanguage(string $question): array
    {
        $english = $this->match($question, ['answer in english', 'reply in english', 'respond in english', 'jawab dalam bahasa inggeris', 'jawab english', 'in english please']);
        $malay = $this->match($question, ['answer in malay', 'reply in malay', 'respond in malay', 'jawab dalam bahasa melayu', 'jawab dalam bm', 'jawab bahasa melayu', 'in malay please']);
        if ($english !== null || $malay !== null) {
            return ['response_language' => $malay !== null && ($english === null || $malay > $english) ? 'ms' : 'en', 'language_basis' => 'explicit_supported_request'];
        }
        $counts = [];
        foreach (['ms' => ['berapa', 'sewa', 'untuk', 'orang', 'ada', 'dekat', 'sini', 'boleh', 'tak', 'sesuai', 'pelajar', 'kereta', 'harga', 'rumah', 'bulan', 'dengan', 'selama', 'ni', 'lagi', 'kucing'],
            'en' => ['how', 'much', 'rent', 'rental', 'for', 'people', 'is', 'this', 'property', 'the', 'monthly', 'can', 'allowed', 'nearby', 'any', 'with', 'without', 'working', 'adults', 'furnished', 'months', 'please']] as $language => $words) {
            $counts[$language] = count(array_filter($words, fn ($word) => $this->match($question, [$word]) !== null));
        }

        return ['response_language' => $counts['ms'] > $counts['en'] ? 'ms' : 'en', 'language_basis' => $counts['ms'] === $counts['en'] ? 'default_english_tie_or_unidentified' : 'heuristic_keyword_dominance'];
    }
}
