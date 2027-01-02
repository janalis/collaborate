<?php

declare(strict_types=1);

namespace Drupal\collaborate\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Janalis\Collaborate\Notification\Messenger\SendNotification;
use Janalis\Collaborate\Notification\Messenger\SendNotificationHandler;
use Janalis\Collaborate\Notification\Messenger\SendWebPush;
use Janalis\Collaborate\Notification\Messenger\SendWebPushHandler;
use Janalis\Collaborate\Notification\NotificationRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/** Writes the notifications and sends the web pushes the bundle queued, with the bundle's own handlers. */
#[QueueWorker(id: 'collaborate', title: new TranslatableMarkup('Collaborate notifications and web pushes'), cron: [
    'time' => 30,
])]
final class MessageWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface
{
    /** How old a notification may be for its push to be tried again, in seconds. */
    private const int LAST_RETRY = 86_400;

    /** @param array<string, mixed> $configuration */
    public function __construct(
        array $configuration,
        string $plugin_id,
        mixed $plugin_definition,
        private readonly ContainerInterface $container,
    ) {
        parent::__construct($configuration, $plugin_id, $plugin_definition);
    }

    /** @param array<string, mixed> $configuration */
    public static function create(
        ContainerInterface $container,
        array $configuration,
        $plugin_id,
        $plugin_definition,
    ): self {
        return new self($configuration, $plugin_id, $plugin_definition, $container);
    }

    public function processItem($data): void
    {
        // The handlers are registered with notifications, and web push: a message of what is now off is dropped.
        if ($data instanceof SendNotification && $this->container->has(SendNotificationHandler::class)) {
            $handler = $this->container->get(SendNotificationHandler::class);
            \assert($handler instanceof SendNotificationHandler);
            $handler($data);
        } elseif ($data instanceof SendWebPush && $this->container->has(SendWebPushHandler::class)) {
            $handler = $this->container->get(SendWebPushHandler::class);
            \assert($handler instanceof SendWebPushHandler);
            try {
                $handler($data);
            } catch (UnrecoverableMessageHandlingException) {
                // Refused for good, which the sender logged: the queue would try the item again at every cron.
            } catch (\RuntimeException $failure) {
                $this->retry($data, $failure);
            }
        }
    }

    /**
     * Has the queue try a push again once as long has passed as since its notification, which makes a few tries of
     * a day; after that day it is let go. Drupal counts no tries, and would take the push before newer items at
     * every cron, each waiting for a push service that is down.
     */
    private function retry(SendWebPush $push, \RuntimeException $failure): void
    {
        $notifications = $this->container->get(NotificationRepository::class);
        \assert($notifications instanceof NotificationRepository);
        $at = $notifications->find($push->notification)?->createdAt;
        $age = null === $at ? self::LAST_RETRY : \Drupal::time()->getCurrentTime() - $at->getTimestamp();
        if ($age < self::LAST_RETRY) {
            throw new DelayedRequeueException(max(60, $age), $failure->getMessage(), 0, $failure);
        }
    }
}
