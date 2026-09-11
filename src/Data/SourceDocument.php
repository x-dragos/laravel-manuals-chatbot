<?php

namespace ManualsChatbot\Data;

final readonly class SourceDocument
{
    /** @param array<string, mixed> $frontmatter */
    public function __construct(
        public string $relativePath,
        public string $slug,
        public string $title,
        public string $markdown,
        public string $contentHash,
        public array $frontmatter,
    ) {}
}
