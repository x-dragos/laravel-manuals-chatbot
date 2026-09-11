<?php

namespace ManualsChatbot\Data;

final readonly class ManualDocument
{
    /** @param list<array{slug: string, heading: string, index: int, content: string}> $sections */
    public function __construct(
        public int $id,
        public int $corpusId,
        public int $generationId,
        public string $slug,
        public string $title,
        public string $markdown,
        public string $contentHash,
        public array $sections = [],
    ) {}
}
