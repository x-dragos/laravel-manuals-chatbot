<?php

namespace ManualsChatbot\Providers;

use Laravel\Ai\Embeddings;
use ManualsChatbot\Contracts\EmbeddingProvider;

final class LaravelEmbeddingProvider implements EmbeddingProvider
{
    public function embed(array $texts, string $provider, string $model, int $dimensions, int $timeout): array
    {
        return Embeddings::for($texts)->dimensions($dimensions)->timeout($timeout)->generate(provider: $provider, model: $model)->embeddings;
    }
}
