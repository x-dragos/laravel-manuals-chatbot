<?php

namespace ManualsChatbot\Data;

final readonly class Answer
{
    /** @param list<Evidence> $evidence */
    public function __construct(
        public string $status,
        public string $text = '',
        public array $evidence = [],
    ) {}
}
