<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Kernel;

use Doctrine\ORM\EntityManagerInterface;
use Drupal\collaborate\Storage\Schema;
use Drupal\Core\CronInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DrupalKernelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\KernelTests\KernelTestBase;
use Janalis\Collaborate\Notification\Entity\Notification;
use Janalis\Collaborate\Notification\Entity\PushSubscription;
use Janalis\Collaborate\Notification\Messenger\SendWebPush;
use Janalis\Collaborate\Notification\Push\PushResult;
use Janalis\Collaborate\Notification\Push\PushSenderInterface;
use Janalis\Collaborate\Notification\Push\WebPushSender;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The queue of the bundle's messages: cron tries again the item whose worker throws, and deletes the others. */
#[RunTestsInSeparateProcesses]
final class MessageWorkerTest extends KernelTestBase implements PushSenderInterface
{
    protected static $modules = ['system', 'user', 'collaborate'];

    private PushResult $answer = PushResult::Sent;

    /** @var list<string> the endpoints pushed to */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSetting('collaborate', [
            'notifications' => [
                'enabled' => true,
                'web_push' => [
                    'enabled' => true,
                    'public_key' => 'public',
                    'private_key' => 'private',
                    'subject' => 'mailto:site@example.com',
                ],
            ],
        ]);
        $this->setSetting('collaborate_mercure', [
            'url' => 'http://127.0.0.1:9/.well-known/mercure',
            'jwt_secret' => str_repeat('k', 32),
        ]);
        $kernel = $this->container->get('kernel');
        self::assertInstanceOf(DrupalKernelInterface::class, $kernel);
        $this->container = $kernel->rebuildContainer();
        // The test is the push service.
        $this->container->set(WebPushSender::class, $this);
        $this->installEntitySchema('user');
        Schema::default()->install();
    }

    public function send(PushSubscription $subscription, ?string $payload): PushResult
    {
        $this->sent[] = $subscription->endpoint;

        return $this->answer;
    }

    public function testARefusedPushIsLetGoAndOneThePushServiceCouldNotTakeIsTriedAgain(): void
    {
        $em = $this->container->get('collaborate.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $subscription = new PushSubscription(
            1,
            'https://fcm.googleapis.com/fcm/send/one',
            'key',
            'auth',
            'aes128gcm',
            new \DateTimeImmutable(),
        );
        $notification = new Notification(1, 'shared', 'record_shared', [], null, new \DateTimeImmutable());
        $em->persist($subscription);
        $em->persist($notification);
        $em->flush();
        $queues = $this->container->get(QueueFactory::class);
        self::assertInstanceOf(QueueFactory::class, $queues);
        $queue = $queues->get('collaborate', true);
        $database = $this->container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $database);
        $cron = $this->container->get(CronInterface::class);
        self::assertInstanceOf(CronInterface::class, $cron);
        $queue->createItem(new SendWebPush((int) $subscription->id, (int) $notification->id));

        $this->answer = PushResult::Failed;
        $cron->run();
        self::assertCount(1, $this->sent);
        self::assertSame(1, $queue->numberOfItems());

        // Past the lease of the item, as at a later cron.
        $database->update('queue')->fields(['expire' => 0])->execute();
        $this->answer = PushResult::Refused;
        $cron->run();
        self::assertCount(2, $this->sent);
        self::assertSame(0, $queue->numberOfItems());
    }
}
