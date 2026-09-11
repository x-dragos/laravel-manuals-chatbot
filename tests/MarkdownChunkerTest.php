<?php

namespace ManualsChatbot\Tests;

use InvalidArgumentException;
use ManualsChatbot\Services\MarkdownChunker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownChunkerTest extends TestCase
{
    public function test_fenced_headings_are_data_and_duplicate_sections_have_stable_anchors(): void
    {
        $body = "# Manual\n\n## Acces\n\nPrima secțiune.\n\n```markdown\n# Nu este titlu\n## Nici secțiune\n```\n\n## Acces\n\nA doua secțiune.\n\n### Copil\n\nDetalii.";
        $chunks = (new MarkdownChunker)->chunk($body, 256);
        self::assertSame(['acces', 'acces-2', 'copil'], array_map(fn ($chunk) => $chunk->sectionSlug, $chunks));
        self::assertSame([1, 2, 3], array_map(fn ($chunk) => $chunk->sectionIndex, $chunks));
        self::assertStringContainsString("```markdown\n# Nu este titlu\n## Nici secțiune\n```", $chunks[0]->content);
        self::assertSame([0, 1, 2], array_map(fn ($chunk) => $chunk->sequence, $chunks));
    }

    /** @param list<string> $headings
     * @param  list<string>  $slugs
     */
    #[DataProvider('collidingHeadings')]
    public function test_duplicate_heading_suffixes_cannot_collide_with_literal_heading_slugs(array $headings, array $slugs): void
    {
        $markdown = "# Manual\n";
        foreach ($headings as $index => $heading) {
            $markdown .= "\n## ".$heading."\n\nSection ".$index.".\n";
        }
        $chunks = (new MarkdownChunker)->chunk($markdown);
        self::assertSame($slugs, array_map(fn ($chunk) => $chunk->sectionSlug, $chunks));
        self::assertCount(count($headings), array_unique(array_map(fn ($chunk) => $chunk->sectionSlug, $chunks)));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function collidingHeadings(): iterable
    {
        yield 'literal suffix follows duplicate' => [['Acces', 'Acces', 'Acces-2'], ['acces', 'acces-2', 'acces-2-2']];
        yield 'literal suffix precedes duplicate' => [['Acces', 'Acces-2', 'Acces'], ['acces', 'acces-2', 'acces-3']];
    }

    public function test_source_sections_preserve_indentation_links_inline_code_and_fenced_boundaries(): void
    {
        $url = 'https://example.test/'.str_repeat('reference', 70);
        $content = "\n    indented_code();\n\n".str_repeat('Înainte ', 40).'[link]('.$url.') și `'.str_repeat('inline code ', 60)."`.\n\n```markdown\n## Not a boundary\n```\n\nLinie cu două spații  \nContinuare.\n";
        $sections = (new MarkdownChunker)->sections("# Manual\n\n## Detalii\n".$content."## Sfârșit\n\nUltima secțiune.");
        self::assertSame(['Manual', 'Detalii', 'Sfârșit'], array_column($sections, 'heading'));
        self::assertSame($content, $sections[1]['content']);
    }

    public function test_utf8_is_not_split_at_byte_boundaries_and_long_sections_keep_identity(): void
    {
        $text = str_repeat('Știință și îndrumări românești. ', 80);
        $chunks = (new MarkdownChunker)->chunk("# Manual\n\n## Îndrumări\n\n".$text, 256);
        self::assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            self::assertTrue(mb_check_encoding($chunk->content, 'UTF-8'));
            self::assertLessThanOrEqual(256, mb_strlen($chunk->content));
            self::assertSame('indrumari', $chunk->sectionSlug);
        }
        self::assertSame(trim($text), implode(' ', array_map(fn ($chunk) => $chunk->content, $chunks)));
    }

    public function test_fence_closer_requires_matching_character_and_length(): void
    {
        $body = "# Manual\n\n## Exemplu\n\n````md\n```\n# Nu este H1\n~~~\n````\n\nFinal.";
        $chunks = (new MarkdownChunker)->chunk($body);
        self::assertCount(1, $chunks);
        self::assertStringContainsString('# Nu este H1', $chunks[0]->content);
    }

    public function test_unclosed_fences_fail_publication(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MarkdownChunker)->chunk("# Manual\n\n```php\nunsafe");
    }

    public function test_multiple_h1_headings_fail_publication(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MarkdownChunker)->chunk("# Unu\n\ntext\n\n# Doi\n\ntext");
    }

    public function test_tilde_fence_preserves_internal_blank_lines(): void
    {
        $chunks = (new MarkdownChunker)->chunk("# Manual\n## Exemplu\n~~~txt\nlinie\n\nlinie\n~~~");
        self::assertSame("~~~txt\nlinie\n\nlinie\n~~~", $chunks[0]->content);
    }
}
