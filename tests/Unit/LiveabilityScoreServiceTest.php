<?php

namespace Tests\Unit;

use App\Services\LiveabilityScoreService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LiveabilityScoreServiceTest extends TestCase
{
    public static function boundaries(): array
    {
        return [[0, 100], [500, 100], [500.01, 80], [1000, 80], [1000.01, 60], [2000, 60],
            [2000.01, 40], [3000, 40], [3000.01, 20], [5000, 20], [5000.01, 0],
            [null, null], [-1, null], ['invalid', null], [INF, null], [NAN, null]];
    }

    #[DataProvider('boundaries')]
    public function test_scores_distance_boundaries(mixed $distance, ?int $expected): void
    {
        $this->assertSame($expected, (new LiveabilityScoreService)->pointsForDistance($distance));
    }

    private function results(): array
    {
        return array_fill_keys(['transportation', 'healthcare', 'education', 'shopping', 'safety'], ['status' => 'success', 'places' => []]);
    }

    public function test_uses_nearest_distance_and_established_weights(): void
    {
        $results = $this->results();
        foreach (['transportation' => 0, 'healthcare' => 750, 'education' => 1500, 'shopping' => 2500, 'safety' => 4500] as $category => $distance) {
            $results[$category]['places'] = [['distance_meters' => 4999], ['distance_meters' => $distance]];
        }

        $result = (new LiveabilityScoreService)->calculate($results);

        $this->assertSame(67.0, $result['overall_score']);
        $this->assertSame(['transportation' => 100, 'healthcare' => 80, 'education' => 60, 'shopping' => 40, 'safety' => 20], $result['category_scores']);
    }

    public function test_successful_empty_results_are_zero_but_short_search_is_incomplete(): void
    {
        $service = new LiveabilityScoreService;

        $this->assertSame(0.0, $service->calculate($this->results())['overall_score']);
        $this->assertNull($service->calculate($this->results(), 1000)['overall_score']);
    }

    public function test_missing_category_failure_and_unknown_distance_are_not_zero(): void
    {
        $service = new LiveabilityScoreService;
        $results = $this->results();
        unset($results['education']);
        $this->assertNull($service->calculate($results)['overall_score']);
        $results = $this->results();
        $results['healthcare']['status'] = 'failed';
        $this->assertNull($service->calculate($results)['category_scores']['healthcare']);
        $results = $this->results();
        $results['shopping']['places'] = [['distance_meters' => 100], ['distance_meters' => null]];

        $result = $service->calculate($results);

        $this->assertNull($result['overall_score']);
        $this->assertSame('missing_distance', $result['category_statuses']['shopping']);
    }
}
