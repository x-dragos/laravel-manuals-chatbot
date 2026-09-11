<?php

namespace ManualsChatbot\Data;

final readonly class SyncResult
{
    public function __construct(
        public int $corpusId,
        public int $generationId,
        public string $status,
        public int $documents,
        public int $chunks,
    ) {}
}
