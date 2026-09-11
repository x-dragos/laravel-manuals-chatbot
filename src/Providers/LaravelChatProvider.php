<?php

namespace ManualsChatbot\Providers;

use Laravel\Ai\Responses\StructuredAgentResponse;
use ManualsChatbot\Contracts\ChatProvider;
use ManualsChatbot\Data\Evidence;
use UnexpectedValueException;

final class LaravelChatProvider implements ChatProvider
{
    public function __construct(private readonly ManualsAgent $agent) {}

    public function answer(string $question, array $evidence, array $history, string $provider, string $model, int $timeout): array
    {
        $prompt = json_encode([
            'question' => $question,
            'history' => array_map(fn (array $message): array => ['role' => $message['role'], 'content' => $message['content']], $history),
            'evidence' => array_map(fn (Evidence $item): array => ['id' => $item->id, 'title' => $item->documentTitle, 'heading' => $item->heading, 'text' => $item->content], $evidence),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $response = $this->agent->prompt($prompt, provider: $provider, model: $model, timeout: $timeout);
        if (! $response instanceof StructuredAgentResponse || ! is_string($response['answer']) || ! is_array($response['citations']) || ! array_is_list($response['citations']) || array_any($response['citations'], fn (mixed $id): bool => ! is_string($id))) {
            throw new UnexpectedValueException('The assistant returned invalid structured output.');
        }

        return ['answer' => $response['answer'], 'citations' => $response['citations']];
    }
}
