<?php

namespace ManualsChatbot\Data;

final readonly class Evidence
{
    public function __construct(
        public string $id,
        public int $corpusId,
        public int $generationId,
        public int $documentId,
        public string $documentTitle,
        public string $sectionSlug,
        public string $heading,
        public string $content,
    ) {}
}
