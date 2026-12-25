<?php

namespace Packstub\Agents\Ai\Gateway;

use Generator;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Gateway\Xai\XaiGateway;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Providers\Provider;
use Packstub\Agents\Exceptions\TurnRefused;

/**
 * xAI keeps nothing of ours: every step sends store=false, so a response cannot be continued by its id. The next step
 * carries the whole previous output exactly as xAI returned it (encrypted reasoning included) through replayBlocks.
 */
class StatelessXaiGateway extends XaiGateway
{
    /** The output of the last response.completed / response.incomplete event of the stream being read. */
    /** @var array<int|string, mixed>|null */
    private ?array $streamedOutput = null;

    private bool $streamReportedError = false;

    /**
     * @param  array<int|string, mixed>  $messages
     * @param  array<int|string, mixed>  $tools
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    protected function buildStepBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        StepContext $stepContext,
    ): array {
        return $this->buildTextRequestBody($provider, $model, $instructions, $messages, $tools, $schema, $options);
    }

    /**
     * @param  array<int|string, mixed>  $messages
     * @param  array<int|string, mixed>  $tools
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    protected function buildTextRequestBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
    ): array {
        $body = parent::buildTextRequestBody($provider, $model, $instructions, $messages, $tools, $schema, $options);
        $body['store'] = false;
        $body['include'] = ['reasoning.encrypted_content'];

        return $body;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function parseTextResponse(array $data, Provider $provider, bool $structured): StepResponse
    {
        $step = parent::parseTextResponse($data, $provider, $structured);
        $step->replayBlocks = array_values($data['output'] ?? []);

        return $step;
    }

    /**
     * @param  mixed  $streamBody
     * @return Generator<int, array<string, mixed>>
     */
    protected function parseServerSentEvents($streamBody): Generator
    {
        foreach (parent::parseServerSentEvents($streamBody) as $data) {
            $this->streamReportedError = $this->streamReportedError || ($data['type'] ?? '') === 'error';

            if (in_array($data['type'] ?? '', ['response.completed', 'response.incomplete'], true)) {
                $this->streamedOutput = $data['response']['output'] ?? null;
            }

            yield $data;
        }
    }

    /**
     * @param  mixed  $streamBody
     */
    protected function processTextStream(string $invocationId, Provider $provider, string $model, $streamBody): Generator
    {
        $this->streamedOutput = null;
        $this->streamReportedError = false;

        $step = yield from parent::processTextStream($invocationId, $provider, $model, $streamBody);

        // Since laravel/ai 1.6 a cut stream ends without a step; a provider's own error stays the SDK's to report.
        if (! $step instanceof StepResponse) {
            return $this->streamReportedError ? $step : throw new TurnRefused(__('The model reply was cut off'));
        }

        $output = $this->takeStreamedOutput();

        // Without the whole output the next step cannot be built, and the response cannot be fetched by id.
        if ($output === null && $step->toolCalls !== []) {
            throw new TurnRefused(__('The model reply was cut off'));
        }

        $step->replayBlocks = array_values($output ?? []);

        return $step;
    }

    /**
     * @param  array<int|string, mixed>  $input
     */
    protected function mapAssistantMessage(AssistantMessage|Message $message, array &$input): void
    {
        if ($message instanceof AssistantMessage && $message->replayBlocks !== []) {
            array_push($input, ...$message->replayBlocks);

            return;
        }

        parent::mapAssistantMessage($message, $input);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private function takeStreamedOutput(): ?array
    {
        return $this->streamedOutput;
    }
}
