<?php

namespace ManualsChatbot\Data;

final readonly class PreparedGeneration
{
    /** @param list<SourceDocument> $documents
     * @param  array{chunker_version: string, chunk_characters: int, embedding_provider: ?string, embedding_model: ?string, embedding_dimensions: ?int, embedding_config_version: string}  $configuration
     */
    public function __construct(
        public int $corpusId,
        public int $generationId,
        public int $revision,
        public array $documents,
        public array $configuration,
        public string $configHash,
        public bool $unchanged = false,
    ) {}
}
