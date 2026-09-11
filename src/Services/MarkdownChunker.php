<?php

namespace ManualsChatbot\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use ManualsChatbot\Data\Chunk;

final class MarkdownChunker
{
    public const string VERSION = '2';

    /** @return list<Chunk> */
    public function chunk(string $markdown, int $maxCharacters = 2400): array
    {
        if ($maxCharacters < 256) {
            throw new InvalidArgumentException('Chunking requires a minimum size of 256 characters.');
        }
        $chunks = [];
        $assignedSlugs = [];
        foreach ($this->sections($markdown) as $sectionIndex => $section) {
            $base = Str::slug($section['heading']) ?: 'section';
            $slug = $base;
            $suffix = 2;
            while (isset($assignedSlugs[$slug])) {
                $slug = $base.'-'.$suffix++;
            }
            $assignedSlugs[$slug] = true;
            foreach ($this->split(trim($section['content']), $maxCharacters) as $part) {
                $chunks[] = new Chunk($slug, $sectionIndex, $section['heading'], $part, count($chunks));
            }
        }

        return $chunks;
    }

    /**
     * Extract frozen source sections without changing content whitespace.
     * Heading boundaries and array indexes also identify previously published chunks.
     *
     * @return list<array{heading: string, content: string}>
     */
    public function sections(string $markdown): array
    {
        if (! mb_check_encoding($markdown, 'UTF-8')) {
            throw new InvalidArgumentException('Manual sections require valid UTF-8.');
        }
        $sections = [];
        $heading = '';
        $lines = [];
        $fence = null;
        $h1Count = 0;
        $sourceLines = explode("\n", $markdown);
        foreach ($sourceLines as $lineIndex => $line) {
            $rawLine = $line.($lineIndex < count($sourceLines) - 1 ? "\n" : '');
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $match)) {
                if ($fence === null) {
                    $fence = $match[1];
                } elseif ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence) && trim($match[2]) === '') {
                    $fence = null;
                }
                $lines[] = $rawLine;

                continue;
            }
            if ($fence === null && preg_match('/^ {0,3}(#{1,3})\s+(.+?)\s*#*$/u', $line, $match)) {
                if (strlen($match[1]) === 1) {
                    $h1Count++;
                }
                if ($heading !== '' || $lines !== []) {
                    $sections[] = ['heading' => $heading, 'content' => implode('', $lines)];
                }
                $heading = trim($match[2]);
                $lines = [];
            } else {
                $lines[] = $rawLine;
            }
        }
        if ($fence !== null || $h1Count !== 1) {
            throw new InvalidArgumentException('Manuals require one H1 and closed Markdown fences.');
        }
        $sections[] = ['heading' => $heading, 'content' => implode('', $lines)];

        return $sections;
    }

    /** @return list<string> */
    private function split(string $content, int $maxCharacters): array
    {
        if ($content === '') {
            return [];
        }
        $blocks = [];
        $buffer = '';
        $fence = null;
        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $match)) {
                if ($fence === null) {
                    if (trim($buffer) !== '') {
                        $blocks[] = [trim($buffer), false];
                    }
                    $buffer = '';
                    $fence = $match[1];
                } elseif ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence) && trim($match[2]) === '') {
                    $buffer .= $line;
                    $blocks[] = [$buffer, true];
                    $buffer = '';
                    $fence = null;

                    continue;
                }
            }
            if ($fence === null && trim($line) === '' && trim($buffer) !== '') {
                $blocks[] = [trim($buffer), false];
                $buffer = '';
            } else {
                $buffer .= $line."\n";
            }
        }
        if (trim($buffer) !== '') {
            $blocks[] = [trim($buffer), false];
        }
        $parts = [];
        $buffer = '';
        foreach ($blocks as [$block, $isFence]) {
            // Fenced blocks stay intact, bounded by max_source_bytes at ingestion.
            $pieces = [];
            while (! $isFence && mb_strlen($block) > $maxCharacters) {
                $piece = mb_substr($block, 0, $maxCharacters);
                $boundary = mb_strrpos($piece, ' ');
                $length = $boundary !== false && $boundary > intdiv($maxCharacters, 2) ? $boundary : $maxCharacters;
                $pieces[] = mb_substr($block, 0, $length);
                $block = ltrim(mb_substr($block, $length));
            }
            $pieces[] = $block;
            foreach ($pieces as $piece) {
                if ($buffer !== '' && mb_strlen($buffer."\n\n".$piece) > $maxCharacters) {
                    $parts[] = $buffer;
                    $buffer = '';
                }
                $buffer = $buffer === '' ? $piece : $buffer."\n\n".$piece;
            }
        }
        if ($buffer !== '') {
            $parts[] = $buffer;
        }

        return $parts;
    }
}
