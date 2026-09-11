<?php

namespace ManualsChatbot\Data;

final readonly class Chunk
{
    public function __construct(
        public string $sectionSlug,
        public int $sectionIndex,
        public string $heading,
        public string $content,
        public int $sequence,
    ) {}
}
