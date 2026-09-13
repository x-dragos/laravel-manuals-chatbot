<?php

namespace ManualsChatbot\Data;

use InvalidArgumentException;

final readonly class ChatStreamEvent
{
    /** @var 'delta'|'end' */
    public string $type;

    public function __construct(string $type, public string $text = '')
    {
        if (! in_array($type, ['delta', 'end'], true)) {
            throw new InvalidArgumentException('Unknown provider stream event.');
        }
        $this->type = $type;
    }
}
