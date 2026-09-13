<?php

namespace ManualsChatbot\Data;

final readonly class AnswerStreamEvent
{
    /** @param 'paragraph'|'complete' $type */
    public function __construct(public string $type, public Answer $answer) {}
}
