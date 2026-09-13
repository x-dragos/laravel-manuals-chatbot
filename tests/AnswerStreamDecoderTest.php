<?php

namespace ManualsChatbot\Tests;

use ManualsChatbot\Data\Evidence;
use ManualsChatbot\Services\AnswerStreamDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class AnswerStreamDecoderTest extends TestCase
{
    public function test_complete_records_are_required_before_publication_and_final_citations_are_deduplicated(): void
    {
        $decoder = $this->decoder();
        $line = json_encode(['answer' => 'Știință 😀', 'citations' => ['source', 'source']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (str_split($line) as $byte) {
            self::assertSame([], $decoder->push($byte));
        }
        $answers = $decoder->push("\n");
        self::assertCount(1, $answers);
        self::assertSame('Știință 😀', $answers[0]->text);
        self::assertCount(1, $answers[0]->evidence);
        self::assertSame([], $decoder->finish());
        self::assertSame('Știință 😀', $decoder->answer()->text);
    }

    #[DataProvider('invalidRecords')]
    public function test_protocol_limits_and_terminal_shape_reject_invalid_provider_data(string $data): void
    {
        $decoder = $this->decoder();
        $this->expectException(Throwable::class);
        $decoder->push($data);
        $decoder->finish();
    }

    public static function invalidRecords(): array
    {
        $valid = "{\"answer\":\"Valid\",\"citations\":[\"source\"]}\n";

        return [
            'empty' => [''],
            'blank' => [" \n"],
            'oversized buffer' => [str_repeat('a', 64001)],
            'oversized complete record' => [str_repeat(' ', 64001)."\n"],
            'oversized wire' => [str_repeat(" \n", 80001)],
            'record count' => [str_repeat($valid, 101)],
            'mixed no evidence after paragraph' => [$valid."{\"status\":\"no_evidence\"}\n"],
            'paragraph after no evidence' => ["{\"status\":\"no_evidence\"}\n".$valid],
            'repeated no evidence' => [str_repeat("{\"status\":\"no_evidence\"}\n", 2)],
            'extra key' => ["{\"answer\":\"Valid\",\"citations\":[\"source\"],\"extra\":true}\n"],
            'unknown terminal status' => ["{\"status\":\"answer\"}\n"],
            'wrong citation type' => ["{\"answer\":\"Valid\",\"citations\":[5]}\n"],
        ];
    }

    private function decoder(): AnswerStreamDecoder
    {
        return new AnswerStreamDecoder([new Evidence('source', 1, 1, 1, 'Manual', 'section', 'Section', 'Contents')]);
    }
}
