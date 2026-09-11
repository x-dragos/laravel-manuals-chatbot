<?php

namespace ManualsChatbot\Tests;

use InvalidArgumentException;
use ManualsChatbot\Services\VectorValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VectorValidatorTest extends TestCase
{
    public function test_valid_vectors_are_explicit_float_arrays(): void
    {
        self::assertSame([[1.0, 0.5]], (new VectorValidator)->validate([[1, 0.5]], 1, 2));
    }

    /** @param array<mixed> $vectors */
    #[DataProvider('invalidVectors')]
    public function test_malformed_or_incompatible_vectors_are_rejected_before_sql(array $vectors): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new VectorValidator)->validate($vectors, 1, 2);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidVectors(): iterable
    {
        yield 'missing result' => [[]];
        yield 'wrong dimensions' => [[[1]]];
        yield 'associative vector' => [[['a' => 1, 'b' => 2]]];
        yield 'string value' => [[['1', 0.5]]];
        yield 'zero norm' => [[[0, 0]]];
        yield 'infinite' => [[[INF, 1]]];
        yield 'not a number' => [[[NAN, 1]]];
        yield 'float32 overflow' => [[[1e39, 1]]];
        yield 'float32 zero underflow' => [[[1e-100, 1e-100]]];
        yield 'too many vectors' => [[[1, 0], [0, 1]]];
    }
}
