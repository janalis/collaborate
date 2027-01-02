<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Kernel;

use Doctrine\ORM\EntityManagerInterface;
use Drupal\collaborate\Storage\Schema;
use Drupal\Core\CronInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DrupalKernelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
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
        $queue = $this->queuePush(new \DateTimeImmutable());
        $this->answer = PushResult::Failed;
        $this->cron();
        self::assertCount(1, $this->sent);
        self::assertSame(1, $queue->numberOfItems());
        // A minute away at least, and not in the way of what is queued since.
        self::assertGreaterThanOrEqual(time() + 50, $this->expires());

        $this->expire();
        $this->answer = PushResult::Refused;
        $this->cron();
        self::assertCount(2, $this->sent);
        self::assertSame(0, $queue->numberOfItems());
    }

    public function testAPushThatKeepsFailingIsTriedLessAndLessOftenThenLetGo(): void
    {
        $queue = $this->queuePush(new \DateTimeImmutable('-2 hours'));
        $this->answer = PushResult::Failed;
        $this->cron();
        self::assertSame(1, $queue->numberOfItems());
        self::assertGreaterThanOrEqual(time() + 7000, $this->expires());
        $queue->deleteQueue();

        $this->sent = [];
        $queue = $this->queuePush(new \DateTimeImmutable('-25 hours'));
        $this->cron();
        self::assertCount(1, $this->sent);
        self::assertSame(0, $queue->numberOfItems());
    }

    private function queuePush(\DateTimeImmutable $at): QueueInterface
    {
        $em = $this->container->get('collaborate.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $subscription = new PushSubscription(
            1,
            'https://fcm.googleapis.com/fcm/send/' . $at->getTimestamp(),
            'key',
            'auth',
            'aes128gcm',
            new \DateTimeImmutable(),
        );
        $notification = new Notification(1, 'shared', 'record_shared', [], null, $at);
        $em->persist($subscription);
        $em->persist($notification);
        $em->flush();
        $queues = $this->container->get(QueueFactory::class);
        self::assertInstanceOf(QueueFactory::class, $queues);
        $queue = $queues->get('collaborate', true);
        $queue->createItem(new SendWebPush((int) $subscription->id, (int) $notification->id));

        return $queue;
    }

    private function cron(): void
    {
        $cron = $this->container->get(CronInterface::class);
        self::assertInstanceOf(CronInterface::class, $cron);
        $cron->run();
    }

    /** When the item queued may be claimed again. */
    private function expires(): int
    {
        return (int) $this->database()->select('queue', 'q')->fields('q', ['expire'])->execute()?->fetchField();
    }

    /** As at a cron past that. */
    private function expire(): void
    {
        $this->database()->update('queue')->fields(['expire' => 0])->execute();
    }

    private function database(): Connection
    {
        $database = $this->container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $database);

        return $database;
    }
}
