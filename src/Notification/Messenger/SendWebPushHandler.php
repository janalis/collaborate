<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Notification\Messenger;

use Janalis\Collaborate\Notification\Push\PushDispatcher;
use Janalis\Collaborate\Notification\Push\PushResult;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends the push a {@see SendWebPush} asks for, unless the browser or the notification is gone. One the push service
 * could not take fails the message, which Messenger retries; one it refuses fails it for good.
 */
final readonly class SendWebPushHandler
{
    public function __construct(
        private PushDispatcher $pushes,
    ) {}

    public function __invoke(SendWebPush $message): void
    {
        match ($this->pushes->sendById($message->subscription, $message->notification)) {
            PushResult::Failed => throw new \RuntimeException('The push service did not take the push.'),
            PushResult::Refused => throw new UnrecoverableMessageHandlingException(
                'The push service refuses the push.',
            ),
            default => null,
        };
    }
}
