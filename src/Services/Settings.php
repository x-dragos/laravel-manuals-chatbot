<?php

namespace ManualsChatbot\Services;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

final class Settings
{
    public function __construct(private readonly Repository $config) {}

    public function connection(): string
    {
        return $this->string('connection');
    }

    public function enabled(string $key): bool
    {
        return $this->config->get('manuals-chatbot.'.$key) === true;
    }

    public function integer(string $key, int $min, int $max): int
    {
        $value = $this->config->get('manuals-chatbot.'.$key);
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('Invalid manuals configuration: '.$key);
        }

        return $value;
    }

    public function string(string $key): string
    {
        $value = $this->config->get('manuals-chatbot.'.$key);
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Explicit manuals configuration required: '.$key);
        }

        return $value;
    }

    public function similarity(): float
    {
        $value = $this->config->get('manuals-chatbot.min_vector_similarity');
        if (! is_numeric($value) || (float) $value <= 0 || (float) $value > 1) {
            throw new InvalidArgumentException('Invalid minimum vector similarity.');
        }

        return (float) $value;
    }

    /** @return array{chunker_version: string, chunk_characters: int, embedding_provider: ?string, embedding_model: ?string, embedding_dimensions: ?int, embedding_config_version: string} */
    public function generation(): array
    {
        $enabled = $this->enabled('embeddings_enabled');

        return [
            'chunker_version' => MarkdownChunker::VERSION,
            'chunk_characters' => $this->integer('chunk_characters', 256, 20000),
            'embedding_provider' => $enabled ? $this->string('embedding_provider') : null,
            'embedding_model' => $enabled ? $this->string('embedding_model') : null,
            'embedding_dimensions' => $enabled ? $this->integer('embedding_dimensions', 1, 16000) : null,
            'embedding_config_version' => $this->string('embedding_config_version'),
        ];
    }

    /** @param array<string, mixed> $configuration */
    public function hash(array $configuration): string
    {
        return hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
    }
}
