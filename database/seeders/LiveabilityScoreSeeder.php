<?php

namespace Database\Seeders;

use App\Models\LiveabilityScore;

class LiveabilityScoreSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::listings() as $code => $listing) {
            $property = $this->property($code);
            $scores = array_combine(array_keys(self::WEIGHTS), $listing['scores']);
            $overall = 0;
            foreach (self::WEIGHTS as $category => $weight) {
                $overall += $scores[$category] * $weight / 100;
            }
            $overall = round($overall, 2);
            $this->saveFixture(LiveabilityScore::class, ['property_id' => $property->id], [
                'overall_score' => $overall, 'transport_score' => $scores['transport'],
                'healthcare_score' => $scores['hospital'], 'education_score' => $scores['education'],
                'shopping_score' => $scores['shopping'], 'safety_score' => $scores['safety'],
                'recreation_score' => null, 'environment_score' => null,
                'category_scores' => $scores,
                'calculation_details' => ['mock' => true, 'source' => 'development_mock', 'weights_percent' => self::WEIGHTS, 'scale' => '0-100', 'hospital_column' => 'healthcare_score', 'disclaimer' => 'Illustrative scores only; no Google Maps, safety dataset or LLM was consulted.'],
                'calculation_version' => 'development-mock-v1', 'calculated_at' => '2026-09-10 09:00:00',
            ]);
            $property->forceFill(['liveability_score' => $overall])->save();
        }
    }
}
