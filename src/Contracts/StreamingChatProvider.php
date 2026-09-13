<?php

namespace ManualsChatbot\Contracts;

use ManualsChatbot\Data\ChatStreamEvent;
use ManualsChatbot\Data\Evidence;

interface StreamingChatProvider
{
    /**
     * @param  list<Evidence>  $evidence
     * @param  list<array{role: string, content: string}>  $history
     * @param  null|callable(): bool  $cancelled
     * @return iterable<ChatStreamEvent> JSONL deltas followed by one normal end event.
     */
    public function stream(string $question, array $evidence, array $history, string $provider, string $model, int $timeout, ?callable $cancelled = null): iterable;
}
