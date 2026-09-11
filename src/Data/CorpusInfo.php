<?php

namespace ManualsChatbot\Data;

final readonly class CorpusInfo
{
    public function __construct(
        public int $id,
        public string $slug,
        public string $language,
        public ?int $activeGenerationId,
    ) {}
}
