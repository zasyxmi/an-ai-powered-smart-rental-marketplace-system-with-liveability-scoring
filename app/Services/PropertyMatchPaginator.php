<?php

namespace App\Services;

use App\Models\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use RuntimeException;
use SplTempFileObject;

class PropertyMatchPaginator
{
    public const CHUNK_SIZE = 200;

    private const BUCKET_MEMORY_BYTES = 8192;

    private const RECORD_BYTES = 21;

    public function __construct(private PropertyMatchingService $matching) {}

    /**
     * Rank every eligible candidate before selecting a page, without duplicating matching logic.
     * Equal-weight criteria produce discrete score buckets; unavailable matches rank last.
     * Each bucket spills IDs to temporary disk after 8 KiB; only 200 candidate models and one
     * page of hydrated results are retained. Fixed-width IDs allow direct seeking on deep pages.
     * Temporary files are released with their objects and no score is stored in the database.
     * This exact PHP ranking still costs O(N) scoring and temporary disk per Best Match request;
     * large production catalogues should use a separately designed indexed ranking solution.
     *
     * @param  array<string, mixed>  $preferences  Validated, selected matching preferences.
     */
    public function paginate(Builder $query, array $preferences, int $perPage = 9): LengthAwarePaginator
    {
        return $query->getModel()->getConnection()->transaction(function () use ($query, $preferences, $perPage): LengthAwarePaginator {
            /** @var array<int, array{file: SplTempFileObject, count: int}> $buckets */
            $buckets = [];
            $total = 0;
            $candidates = (clone $query)->withoutEagerLoads()
                ->with(['rules:id,property_id,preferred_gender,preferred_occupation,smoking_allowed,pets_allowed,quiet_environment',
                    'liveabilityScoreRecord', 'officialNearbyFacilities:id,property_id,category,google_place_id,distance_meters'])->reorder()
                ->select(['properties.id', 'properties.address', 'properties.city', 'properties.state', 'properties.monthly_rent', 'properties.pricing_type', 'properties.latitude', 'properties.longitude', 'properties.liveability_score']);
            foreach ($candidates->lazyById(self::CHUNK_SIZE, 'properties.id', 'id') as $property) {
                $result = $this->matching->match($property, $preferences);
                $score = $result['match_percentage'] === null ? -1 : (int) round($result['match_percentage'] * 100);
                if (! isset($buckets[$score])) {
                    $buckets[$score] = ['file' => new SplTempFileObject(self::BUCKET_MEMORY_BYTES), 'count' => 0];
                }
                $record = str_pad((string) $property->id, self::RECORD_BYTES - 1, '0', STR_PAD_LEFT)."\n";
                if ($buckets[$score]['file']->fwrite($record) !== self::RECORD_BYTES) {
                    throw new RuntimeException('Unable to write temporary property ranking.');
                }
                $buckets[$score]['count']++;
                $total++;
            }

            krsort($buckets, SORT_NUMERIC);
            $page = LengthAwarePaginator::resolveCurrentPage();
            $offset = ($page - 1) * $perPage;
            $ids = [];
            foreach ($buckets as $bucket) {
                if ($offset >= $bucket['count']) {
                    $offset -= $bucket['count'];

                    continue;
                }
                if ($bucket['file']->fseek($offset * self::RECORD_BYTES) !== 0) {
                    throw new RuntimeException('Unable to read temporary property ranking.');
                }
                $take = min($perPage - count($ids), $bucket['count'] - $offset);
                for ($index = 0; $index < $take; $index++) {
                    $record = $bucket['file']->fread(self::RECORD_BYTES);
                    if ($record === false || strlen($record) !== self::RECORD_BYTES) {
                        throw new RuntimeException('Incomplete temporary property ranking.');
                    }
                    $ids[] = (int) trim($record);
                }
                $offset = 0;
                if (count($ids) === $perPage) {
                    break;
                }
            }

            $pageModels = $ids === [] ? collect() : (clone $query)->whereKey($ids)->get()->keyBy('id');
            $items = new Collection(collect($ids)->map(fn (int $id): ?Property => $pageModels->get($id))->filter()->values()->all());

            return new LengthAwarePaginator($items, $total, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        });
    }
}
