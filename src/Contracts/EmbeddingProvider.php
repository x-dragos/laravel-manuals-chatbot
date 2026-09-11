<?php

namespace ManualsChatbot\Contracts;

interface EmbeddingProvider
{
    /** @param list<string> $texts
     * @return array<mixed> Raw provider output, validated before persistence or comparison.
     */
    public function embed(array $texts, string $provider, string $model, int $dimensions, int $timeout): array;
}
