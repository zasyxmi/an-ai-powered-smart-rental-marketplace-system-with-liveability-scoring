<?php

namespace App\Console\Commands;

use App\Exceptions\GroundingException;
use App\Services\AI\GoogleMapsGroundingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:grounding-test {property_id} {category=healthcare}')]
#[Description('Run one local-only Maps Experience agent tools diagnostic request (may incur charges)')]
class TestMapsGrounding extends Command
{
    public function handle(GoogleMapsGroundingService $grounding): int
    {
        if (! app()->environment('local')) {
            $this->error('Grounding diagnostics are restricted to local development. No request was sent.');

            return self::FAILURE;
        }
        $id = filter_var($this->argument('property_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Provide a positive integer property ID.');

            return self::FAILURE;
        }
        $started = hrtime(true);
        try {
            $result = $grounding->search($id, $this->argument('category'))->diagnostic();
        } catch (GroundingException $exception) {
            $this->error('Grounding failed ['.$exception->classification.']: '.$exception->getMessage());
            $this->line('Response duration: '.(int) round((hrtime(true) - $started) / 1_000_000).' ms');
            $this->line('DeepSeek request made: no');

            return self::FAILURE;
        }
        $this->line('Provider: Google Maps Experience agent tools');
        $this->line('Property ID: '.$result['property_id']);
        $this->line('Category: '.$result['category']);
        $this->line('Summary received: '.($result['summary_received'] ? 'yes' : 'no'));
        $this->line('Returned places: '.$result['place_count']);
        $this->line('Valid associated Google Maps source links: '.$result['valid_source_link_count']);
        $this->line('Response duration: '.$result['duration_ms'].' ms');
        $this->line('Data status: '.$result['status']);
        $this->line('DeepSeek request made: no');
        $this->line('Location bias is not a hard radius restriction; results are not exhaustive.');
        if ($result['status'] === 'partial') {
            $this->error('Connection received incomplete grounding data: '.implode(', ', $result['issues']).'. No content was displayed.');

            return self::FAILURE;
        }
        $this->info('Connection successful. No grounding content was printed or persisted.');

        return self::SUCCESS;
    }
}
