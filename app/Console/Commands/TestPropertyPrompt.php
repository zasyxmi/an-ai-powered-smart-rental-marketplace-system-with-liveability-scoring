<?php

namespace App\Console\Commands;

use App\Services\AI\PromptBuilderService;
use App\Services\AI\RelevantDataRetrievalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Signature('ai:prompt-test {property_id} {question}')]
#[Description('Prepare sanitized Ask AI messages locally without Google or DeepSeek requests')]
class TestPropertyPrompt extends Command
{
    public function handle(RelevantDataRetrievalService $retrieval, PromptBuilderService $prompts): int
    {
        if (! app()->environment('local')) {
            $this->error('Prompt diagnostics are restricted to local development. No request was made.');

            return self::FAILURE;
        }
        $id = filter_var($this->argument('property_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Provide a positive integer property ID.');

            return self::FAILURE;
        }
        $question = $this->argument('question');
        try {
            $context = $retrieval->retrieve($id, $question, executeGrounding: false);
            $prepared = $prompts->prepare($context, $question);
        } catch (ModelNotFoundException|HttpException) {
            $this->error('Property is not available for public prompt preparation.');

            return self::FAILURE;
        } catch (ValidationException) {
            $this->error('Provide a valid question within the configured length limit.');

            return self::FAILURE;
        } catch (\LogicException) {
            $this->error('The Ask AI prompt configuration is invalid.');

            return self::FAILURE;
        }
        $this->output->write(json_encode($prepared->diagnostic(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL, true, OutputInterface::OUTPUT_RAW);

        return $prepared->metadata()['blocking_issue'] === null ? self::SUCCESS : self::FAILURE;
    }
}
