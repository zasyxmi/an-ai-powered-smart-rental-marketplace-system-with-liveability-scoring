<?php

namespace App\Console\Commands;

use App\Services\AI\PropertyRetrievalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\Console\Output\OutputInterface;

#[Signature('ai:retrieve {property_id : Public property ID}')]
#[Description('Inspect allowlisted property context locally without calling an external API')]
class RetrieveAIProperty extends Command
{
    public function handle(PropertyRetrievalService $retrieval): int
    {
        if (! app()->environment('local')) {
            $this->error('ai:retrieve is restricted to local development.');

            return self::FAILURE;
        }
        $id = filter_var($this->argument('property_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Provide a positive integer property ID.');

            return self::FAILURE;
        }
        try {
            $context = $retrieval->retrieve($id);
        } catch (ModelNotFoundException) {
            $this->error('Property not found or unavailable for public retrieval.');

            return self::FAILURE;
        }
        $this->output->write(json_encode($context->forLLM(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL, true, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
