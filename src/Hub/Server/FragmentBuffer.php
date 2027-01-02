<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Hub\Server;

use Ratchet\RFC6455\Messaging\Message;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;

/**
 * Reads frames into messages, each fragment held counting for the memory it takes on top of its bytes: the limit on
 * a message's size then bounds its fragments too. Empty ones, which add no byte, would otherwise pile up without end.
 */
final class FragmentBuffer extends MessageBuffer
{
    /** About what a frame takes in memory besides its payload, bytes. */
    public const int OVERHEAD = 256;

    #[\Override]
    public function newMessage(): MessageInterface
    {
        return new class extends Message {
            #[\Override]
            public function getPayloadLength(): int
            {
                return parent::getPayloadLength() + ($this->count() * FragmentBuffer::OVERHEAD);
            }
        };
    }
}
