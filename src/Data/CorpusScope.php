<?php

namespace ManualsChatbot\Data;

use InvalidArgumentException;

final readonly class CorpusScope
{
    /** @var non-empty-list<int> */
    public array $ids;

    /** @param array<mixed> $ids Authorized corpus IDs supplied by the host. */
    public function __construct(array $ids)
    {
        if ($ids === []) {
            throw new InvalidArgumentException('An authorized corpus scope is required.');
        }
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new InvalidArgumentException('Corpus IDs must be positive integers.');
            }
        }
        $this->ids = array_values(array_unique($ids));
    }
}
