<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Notification\Messenger;

use Janalis\Collaborate\Notification\Push\PushDispatcher;
use Janalis\Collaborate\Notification\Push\PushResult;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends the push a {@see SendWebPush} asks for, unless the browser or the notification is gone. One the push service
 * could not take fails the message, which Messenger retries; one it refuses fails it for good. Handled where it was
 * dispatched, it fails nothing: the error would reach who notifies, and no transport would retry it.
 */
final readonly class SendWebPushHandler
{
    public function __construct(
        private PushDispatcher $pushes,
    ) {}

    /** @param bool $inline whether the message is handled where it was dispatched, no transport in between */
    public function __invoke(SendWebPush $message, bool $inline = false): void
    {
        $result = $this->pushes->sendById($message->subscription, $message->notification);
        if ($inline) {
            return;
        }
        match ($result) {
            PushResult::Failed => throw new \RuntimeException('The push service did not take the push.'),
            PushResult::Refused => throw new UnrecoverableMessageHandlingException(
                'The push service refuses the push.',
            ),
            default => null,
        };
    }
}
