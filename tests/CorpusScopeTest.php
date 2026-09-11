<?php

namespace ManualsChatbot\Tests;

use InvalidArgumentException;
use ManualsChatbot\Data\CorpusScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CorpusScopeTest extends TestCase
{
    public function test_scope_retains_only_explicit_unique_positive_corpus_ids(): void
    {
        self::assertSame([7, 2], (new CorpusScope([7, 2, 7]))->ids);
    }

    /** @param array<mixed> $ids */
    #[DataProvider('invalidScopes')]
    public function test_scope_fails_closed(array $ids): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CorpusScope($ids);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidScopes(): iterable
    {
        yield 'empty' => [[]];
        yield 'zero' => [[0]];
        yield 'negative' => [[-2]];
        yield 'string' => [['7']];
        yield 'mixed' => [[7, null]];
    }
}
