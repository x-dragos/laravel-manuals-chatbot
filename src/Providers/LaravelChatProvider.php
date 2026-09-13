<?php

namespace ManualsChatbot\Providers;

use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use ManualsChatbot\Contracts\ChatProvider;
use ManualsChatbot\Contracts\StreamingChatProvider;
use ManualsChatbot\Data\ChatStreamEvent;
use ManualsChatbot\Data\Evidence;
use UnexpectedValueException;

final class LaravelChatProvider implements ChatProvider, StreamingChatProvider
{
    public function __construct(
        private readonly ManualsAgent $agent,
        private readonly StreamingManualsAgent $streamingAgent,
    ) {}

    public function answer(string $question, array $evidence, array $history, string $provider, string $model, int $timeout): array
    {
        $prompt = $this->prompt($question, $evidence, $history);
        $response = $this->agent->prompt($prompt, provider: $provider, model: $model, timeout: $timeout);
        if (! $response instanceof StructuredAgentResponse || ! is_string($response['answer']) || ! is_array($response['citations']) || ! array_is_list($response['citations']) || array_any($response['citations'], fn (mixed $id): bool => ! is_string($id))) {
            throw new UnexpectedValueException('The assistant returned invalid structured output.');
        }

        return ['answer' => $response['answer'], 'citations' => $response['citations']];
    }

    public function stream(string $question, array $evidence, array $history, string $provider, string $model, int $timeout, ?callable $cancelled = null): iterable
    {
        if ($cancelled !== null && $cancelled()) {
            return;
        }
        $ended = false;
        $response = $this->streamingAgent->stream($this->prompt($question, $evidence, $history), provider: $provider, model: $model, timeout: $timeout);
        foreach ($response as $event) {
            if ($cancelled !== null && $cancelled()) {
                return;
            }
            if ($ended || $event instanceof Error) {
                throw new UnexpectedValueException('The assistant stream failed.');
            }
            if ($event instanceof TextDelta) {
                yield new ChatStreamEvent('delta', $event->delta);
            } elseif ($event instanceof StreamEnd) {
                if ($event->reason !== 'stop') {
                    throw new UnexpectedValueException('The assistant stream did not finish normally.');
                }
                $ended = true;
            }
            // Check before advancing the SDK generator, including after consumer publication.
            if ($cancelled !== null && $cancelled()) {
                return;
            }
        }
        if (! $ended) {
            throw new UnexpectedValueException('The assistant stream was truncated.');
        }
        yield new ChatStreamEvent('end');
    }

    /**
     * @param  list<Evidence>  $evidence
     * @param  list<array{role: string, content: string}>  $history
     */
    private function prompt(string $question, array $evidence, array $history): string
    {
        return json_encode([
            'question' => $question,
            'history' => array_map(fn (array $message): array => ['role' => $message['role'], 'content' => $message['content']], $history),
            'evidence' => array_map(fn (Evidence $item): array => ['id' => $item->id, 'title' => $item->documentTitle, 'heading' => $item->heading, 'text' => $item->content], $evidence),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
