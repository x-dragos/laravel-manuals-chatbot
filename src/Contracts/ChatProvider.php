<?php

namespace ManualsChatbot\Contracts;

use ManualsChatbot\Data\Evidence;

interface ChatProvider
{
    /** @param list<Evidence> $evidence
     * @param  list<array{role: string, content: string}>  $history
     * @return array<string, mixed> Raw structured output, validated before returning an answer.
     */
    public function answer(string $question, array $evidence, array $history, string $provider, string $model, int $timeout): array;
}
