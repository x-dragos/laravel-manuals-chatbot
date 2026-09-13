<?php

namespace ManualsChatbot\Services;

use ManualsChatbot\Data\Answer;
use ManualsChatbot\Data\Evidence;
use UnexpectedValueException;

/** @internal Validates complete records before any provider text is published. */
final class AnswerStreamDecoder
{
    private string $buffer = '';

    private int $bytes = 0;

    private int $records = 0;

    private bool $noEvidence = false;

    private string $text = '';

    /** @var array<string, Evidence> */
    private array $allowed = [];

    /** @var array<string, Evidence> */
    private array $citations = [];

    /** @param list<Evidence> $evidence */
    public function __construct(array $evidence)
    {
        foreach ($evidence as $item) {
            $this->allowed[$item->id] = $item;
        }
    }

    /** @return list<Answer> */
    public function push(string $delta): array
    {
        $this->bytes += strlen($delta);
        if ($this->bytes > 160000) {
            throw new UnexpectedValueException('Stream exceeds the wire limit.');
        }
        $this->buffer .= $delta;
        $answers = [];
        while (($newline = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $newline);
            $this->buffer = substr($this->buffer, $newline + 1);
            $answer = $this->decode($line);
            if ($answer !== null) {
                $answers[] = $answer;
            }
        }
        if (strlen($this->buffer) > 64000) {
            throw new UnexpectedValueException('Stream record exceeds the buffer limit.');
        }

        return $answers;
    }

    /** @return list<Answer> */
    public function finish(): array
    {
        $answer = $this->decode($this->buffer);
        $this->buffer = '';
        if (! $this->noEvidence && $this->text === '') {
            throw new UnexpectedValueException('Stream contains no answer.');
        }

        return $answer === null ? [] : [$answer];
    }

    public function answer(): Answer
    {
        return $this->noEvidence
            ? new Answer('no_evidence')
            : new Answer('answer', $this->text, array_values($this->citations));
    }

    private function decode(string $line): ?Answer
    {
        if (strlen($line) > 64000 || ! mb_check_encoding($line, 'UTF-8')) {
            throw new UnexpectedValueException('Invalid stream record encoding or size.');
        }
        if (trim($line) === '') {
            return null;
        }
        if (++$this->records > 100 || $this->noEvidence) {
            throw new UnexpectedValueException('Unexpected stream record.');
        }
        $record = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($record) || array_is_list($record)) {
            throw new UnexpectedValueException('Stream record must be an object.');
        }
        if ($record === ['status' => 'no_evidence'] && $this->text === '') {
            $this->noEvidence = true;

            return null;
        }
        if (count($record) !== 2 || ! isset($record['answer'], $record['citations']) || ! is_string($record['answer']) || trim($record['answer']) === '' || mb_strlen($record['answer']) > 4000 || ! is_array($record['citations']) || ! array_is_list($record['citations']) || $record['citations'] === []) {
            throw new UnexpectedValueException('Invalid stream paragraph.');
        }
        $citations = [];
        foreach ($record['citations'] as $citation) {
            if (! is_string($citation) || ! isset($this->allowed[$citation])) {
                throw new UnexpectedValueException('Invalid stream citation.');
            }
            $citations[$citation] = $this->allowed[$citation];
        }
        $text = trim($record['answer']);
        $aggregate = $this->text === '' ? $text : $this->text."\n\n".$text;
        if (mb_strlen($aggregate) > 12000) {
            throw new UnexpectedValueException('Stream answer exceeds the character limit.');
        }
        $this->text = $aggregate;
        $this->citations += $citations;

        return new Answer('answer', $text, array_values($citations));
    }
}
