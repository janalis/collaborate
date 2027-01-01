<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Functional\Draft;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Janalis\Collaborate\Doctrine\PortableSchema;
use Janalis\Collaborate\Draft\Dialect\JournalDialect;
use Janalis\Collaborate\Draft\Dialect\MySqlDialect;
use Janalis\Collaborate\Draft\Dialect\PostgreSqlDialect;
use Janalis\Collaborate\Draft\Dialect\SqliteDialect;
use Janalis\Collaborate\Draft\DraftBusyException;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\DraftLocks;
use Janalis\Collaborate\Draft\DraftSource;
use Janalis\Collaborate\Draft\DraftText;
use Janalis\Collaborate\Draft\DraftTooLargeException;
use Janalis\Collaborate\Draft\DraftValues;
use Janalis\Collaborate\Draft\DraftView;
use Janalis\Collaborate\Draft\EventValidator;
use Janalis\Collaborate\Draft\FieldDefinitions;
use Janalis\Collaborate\Draft\FieldEvents;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\JournalStore;
use Janalis\Collaborate\Draft\SourceHistory;
use Janalis\Collaborate\Entity\Draft;
use Janalis\Collaborate\Tests\Fixtures\Draft\InterleavingConnection;
use Janalis\Collaborate\Tests\Fixtures\Draft\JsonAssertions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The journal on each database it speaks to, its tables created from the bundle's mapping: SQLite always,
 * PostgreSQL when `COLLABORATE_POSTGRES_URL` names a test database, MariaDB or MySQL with `COLLABORATE_DATABASE_URL`.
 * Parallel workers use `<database>_t<TEST_TOKEN>` on both servers, isolating schema resets and named locks.
 */
#[CoversClass(DraftJournal::class)]
#[CoversClass(JournalDialect::class)]
#[CoversClass(MySqlDialect::class)]
#[CoversClass(PostgreSqlDialect::class)]
#[CoversClass(SqliteDialect::class)]
#[CoversClass(PortableSchema::class)]
#[UsesClass(DraftSource::class)]
#[UsesClass(DraftText::class)]
#[UsesClass(DraftValues::class)]
#[UsesClass(EventValidator::class)]
#[UsesClass(FieldEvents::class)]
#[UsesClass(SourceHistory::class)]
#[UsesClass(FieldDefinitions::class)]
#[UsesClass(DraftLocks::class)]
#[CoversClass(DraftView::class)]
#[CoversClass(JournalStore::class)]
#[CoversClass(DraftBusyException::class)]
#[CoversClass(DraftTooLargeException::class)]
#[UsesClass(FieldNames::class)]
final class DraftJournalPlatformsTest extends TestCase
{
    use JsonAssertions;

    /** @var array<string, array{type: string, initial: mixed}> */
    private const array FIELDS = [
        'title' => ['type' => 'text', 'initial' => 'Hello'],
        'choice' => ['type' => 'value', 'initial' => 'a'],
        'notes[__collection__]' => ['type' => 'collection', 'initial' => ['p0']],
        'notes[@p0]' => ['type' => 'member', 'initial' => ['alive' => true, 'order' => 1, 'recordId' => null]],
        'notes[__member__]' => ['type' => 'member', 'initial' => ['alive' => false, 'order' => 0, 'recordId' => null]],
    ];

    /** @var list<Connection> */
    private array $connections = [];

    private ?string $file = null;

    /** @var array<string, true> databases this process created for its parallel test token */
    private static array $created = [];

    /** @return iterable<string, array{string}> */
    public static function platforms(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MariaDB or MySQL' => ['mysql'];
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        if (null !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    #[DataProvider('platforms')]
    public function testADraftIsJoinedEditedSavedAndPurged(string $platform): void
    {
        $db = $this->database($platform);
        $journal = new DraftJournal($db, firstGeneration: 1);
        $view = $journal->join('record', self::FIELDS);
        self::assertSame(1, $view['generation']);
        // Joined again, by another page: the draft's row is created once.
        self::assertSame(
            1,
            new DraftJournal($this->connect($platform), firstGeneration: 7)->join('record', self::FIELDS)['generation'],
        );

        $event = [
            'id' => '12345678-1234-1234-1234-123456789abc',
            'generation' => 1,
            'seen' => 0,
            'field' => 'choice',
            'kind' => 'value',
            'version' => 0,
            'value' => 'b',
        ];
        $accepted = $journal->append('record', self::FIELDS, $event, 1, 'Alice');
        // MySQL returns JSON objects with their keys sorted.
        self::assertSameJson($accepted, $journal->append('record', self::FIELDS, $event, 1, 'Alice'));
        $replay = new DraftJournal($this->connect($platform))->replay('record', self::FIELDS, 0);
        self::assertCount(1, $replay['events']);
        self::assertSame('b', $replay['fields']['choice']['value']);

        // A save: the record still holds what the draft saw of it, then the checkpoint, with the collection's order.
        $journal->lock('record');
        $journal->lockSave(
            'record',
            1,
            $replay['revision'],
            array_map(static fn(array $field): mixed => $field['initial'], self::FIELDS),
        );
        $journal->saved(
            'record',
            [
                'choice' => 'b',
                'notes[__collection__]' => ['p0'],
                'notes[@p0]' => [
                    'alive' => true,
                    'order' => 1,
                    'recordId' => null,
                ],
            ],
            ['userId' => 1, 'label' => 'Alice'],
        );
        $journal->unlock('record');
        self::assertSame(['notes' => ['p0']], $journal->listKeys('record'));
        $this->expectSaveConflict($journal);

        self::assertSame(1, $journal->purge(new \DateTimeImmutable('+1 year')));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM collaborate_draft'));
    }

    #[DataProvider('platforms')]
    public function testADraftsWritersWaitForEachOther(string $platform): void
    {
        $this->database($platform);
        $first = new DraftJournal($this->connect($platform), limits: ['locks' => ['save' => 1, 'writer' => 1]]);
        $second = new DraftJournal($this->connect($platform), limits: ['locks' => ['save' => 1, 'writer' => 1]]);
        $first->lock('record');
        $first->lock('record');
        $first->unlock('record');
        try {
            $second->lock('record', 0);
            self::fail('A draft another writer holds is busy.');
        } catch (ServiceUnavailableHttpException) {
        }
        $first->unlock('record');
        $second->lock('record', 0);
        $second->reset();
        // A lock never taken is released as nothing.
        $second->unlock('other');
        $first->lock('record', 0);
        $first->unlock('record');
        self::assertTrue(true);
    }

    /** @return array<string, mixed> a first edit of a source field */
    private static function sourceEdit(): array
    {
        $id = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

        return [
            'id' => $id,
            'generation' => 1,
            'seen' => 0,
            'field' => 'source',
            'kind' => 'operations',
            'version' => 0,
            'operations' => [[
                '__className' => 'SourceTransaction',
                'id' => $id,
                'clock' => 1,
                'baseVersion' => 0,
                'inserts' => [['id' => $id . ':0', 'after' => ['run' => 'initial', 'offset' => 0], 'text' => 'b']],
                'deletes' => [],
            ]],
        ];
    }

    /** On SQLite a second writer waits for the first whatever it writes. */
    #[TestWith(['mysql'])]
    #[TestWith(['pgsql'])]
    public function testTheFirstEditsOfTwoDraftsDoNotWaitForEachOther(string $platform): void
    {
        $this->database($platform);
        $fields = ['source' => ['type' => 'source', 'initial' => 'a']];
        $slow = $this->connect($platform);
        $peer = new DraftJournal($slow, firstGeneration: 1);
        $peer->join('b', $fields);
        $db = $this->connect($platform);
        $db->executeStatement(
            'mysql' === $platform ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'",
        );
        $journal = new DraftJournal($db, firstGeneration: 1);
        $journal->join('a', $fields);

        // Another draft's first edit is not committed yet.
        $slow->beginTransaction();
        $peer->append('b', $fields, self::sourceEdit(), 2, 'Bob');
        try {
            self::assertSame(1, $journal->append('a', $fields, self::sourceEdit(), 1, 'Alice')['revision']);
        } finally {
            $slow->rollBack();
        }
    }

    /** PostgreSQL reads each statement of a transaction from its own snapshot, unless the isolation level says otherwise. */
    #[TestWith(['mysql', 'FROM collaborate_draft_event'])]
    #[TestWith(['mysql', 'FROM collaborate_draft_field'])]
    #[TestWith(['pgsql', 'FROM collaborate_draft_event'])]
    #[TestWith(['pgsql', 'FROM collaborate_draft_field'])]
    public function testAReplyHoldsNoEventNewerThanItsRevision(string $platform, string $pattern): void
    {
        $this->database($platform);
        $fields = ['source' => ['type' => 'source', 'initial' => 'a']];
        $peer = new DraftJournal($this->connect($platform), firstGeneration: 1);
        $peer->join('record', $fields);
        $params = $this->connect($platform)->getParams();
        $reader = DriverManager::getConnection(['wrapperClass' => InterleavingConnection::class] + $params);
        \assert($reader instanceof InterleavingConnection);
        $this->connections[] = $reader;
        $reader->pattern = $pattern;
        $reader->before = static function () use ($peer, $fields): void {
            $peer->append('record', $fields, self::sourceEdit(), 2, 'Bob');
        };
        $journal = new DraftJournal($reader, firstGeneration: 1);

        $view = $journal->replay('record', $fields, 0);

        self::assertNull($reader->before);
        self::assertSame(0, $view['revision']);
        self::assertSame([], $view['events']);
        self::assertSame('a', $view['fields']['source']['value']);
        self::assertSame([], $view['fields']['source']['sourceEvents'] ?? []);
        $next = $journal->replay('record', $fields, 0);
        self::assertSame(1, $next['revision']);
        self::assertCount(1, $next['events']);
        self::assertCount(1, $next['fields']['source']['sourceEvents'] ?? []);

        // A page that joins reads the same way, and inside the application's own transaction too.
        $reader->beginTransaction();
        $reader->fetchOne('SELECT COUNT(*) FROM collaborate_draft');
        self::assertSame(1, $journal->join('record', $fields)['revision']);
        $reader->commit();
    }

    public function testAPageThatJoinsReadsOneSnapshotOnPostgreSql(): void
    {
        $this->database('pgsql');
        $fields = ['source' => ['type' => 'source', 'initial' => 'a']];
        $peer = new DraftJournal($this->connect('pgsql'), firstGeneration: 1);
        $reader = DriverManager::getConnection(['wrapperClass' => InterleavingConnection::class]
        + $this->connect('pgsql')->getParams());
        \assert($reader instanceof InterleavingConnection);
        $this->connections[] = $reader;
        $reader->pattern = 'FROM collaborate_draft_event';
        $reader->before = static function () use ($peer, $fields): void {
            $peer->append('record', $fields, self::sourceEdit(), 2, 'Bob');
        };

        $view = new DraftJournal($reader, firstGeneration: 1)->join('record', $fields);

        self::assertNull($reader->before);
        self::assertSame(0, $view['revision']);
        self::assertSame([], $view['events']);
    }

    public function testAnSqliteWriterDoesNotLoseToAWriteAfterItsFirstRead(): void
    {
        $this->database('sqlite');
        $peer = $this->connect('sqlite');
        // Readers and a writer go on together only in this mode.
        self::assertSame('wal', $peer->fetchOne('PRAGMA journal_mode = WAL'));
        $peer->executeStatement('CREATE TABLE other (value INTEGER)');
        $peer->executeStatement('PRAGMA busy_timeout = 50');
        $db = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'path' => (string) $this->file,
            'wrapperClass' => InterleavingConnection::class,
        ]);
        \assert($db instanceof InterleavingConnection);
        $this->connections[] = $db;
        $journal = new DraftJournal($db, firstGeneration: 1);
        $journal->join('record', self::FIELDS);
        $refused = null;
        // The application writes something else once the journal has read its draft.
        $db->pattern = 'FROM collaborate_draft_field';
        $db->before = static function () use ($peer, &$refused): void {
            try {
                $peer->executeStatement('INSERT INTO other (value) VALUES (1)');
                $refused = false;
            } catch (LockWaitTimeoutException) {
                $refused = true;
            }
        };

        $accepted = $journal->append(
            'record',
            self::FIELDS,
            [
                'id' => '12345678-1234-1234-1234-123456789abc',
                'generation' => 1,
                'seen' => 0,
                'field' => 'choice',
                'kind' => 'value',
                'version' => 0,
                'value' => 'b',
            ],
            1,
            'Alice',
        );

        self::assertSame(1, $accepted['revision']);
        // The journal held the database from its first statement: the other write waits for it, or retries.
        self::assertTrue($refused);
    }

    /** A save the draft moved on from is a conflict, on every platform. */
    private function expectSaveConflict(DraftJournal $journal): void
    {
        $journal->lock('record');
        try {
            $journal->lockSave('record', 1, 0, ['choice' => 'z']
            + array_map(static fn(array $field): mixed => $field['initial'], self::FIELDS));
            self::fail('The record changed since the draft saw it.');
        } catch (ConflictHttpException) {
        } finally {
            $journal->unlock('record');
        }
    }

    /** The platform's test database, its draft tables created anew from the bundle's mapping. */
    private function database(string $platform): Connection
    {
        $db = $this->connect($platform);
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(
            (string) new \ReflectionClass(Draft::class)->getFileName(),
        )]);
        $config->enableNativeLazyObjects(true);
        $events = new EventManager();
        $events->addEventListener(Events::loadClassMetadata, new PortableSchema());
        $manager = new EntityManager($db, $config, $events);
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($manager);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        return $db;
    }

    private function connect(string $platform): Connection
    {
        if ('sqlite' === $platform) {
            $this->file ??= sys_get_temp_dir() . '/collaborate-journal-' . bin2hex(random_bytes(4)) . '.sqlite';
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        } elseif ('mysql' === $platform) {
            $url =
                $_SERVER['COLLABORATE_DATABASE_URL']
                ?? $_ENV['COLLABORATE_DATABASE_URL']
                ?? getenv('COLLABORATE_DATABASE_URL');
            if (!\is_string($url) || '' === $url) {
                self::markTestSkipped('COLLABORATE_DATABASE_URL names no test database.');
            }
            // Use the same TEST_TOKEN database and lock namespace as the other MySQL fixtures.
            $connection = DraftJournalTest::connection();
        } else {
            $variable = 'COLLABORATE_POSTGRES_URL';
            $url = $_SERVER[$variable] ?? $_ENV[$variable] ?? getenv($variable);
            if (!\is_string($url) || '' === $url) {
                self::markTestSkipped($variable . ' names no test database.');
            }
            $params = new DsnParser([
                'postgres' => 'pdo_pgsql',
                'postgresql' => 'pdo_pgsql',
                'pgsql' => 'pdo_pgsql',
            ])->parse($url);
            $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
            $name = $params['dbname'] ?? null;
            if (\is_string($token) && '' !== $token && null !== $name) {
                $params['dbname'] = $name . '_t' . (string) preg_replace('/\W/', '_', $token);
                if (!isset(self::$created[$params['dbname']])) {
                    // Connect to the existing base database to create the worker's separate database.
                    $server = DriverManager::getConnection(['dbname' => $name] + $params);
                    if (
                        false === $server->fetchOne('SELECT 1 FROM pg_database WHERE datname = ?', [$params['dbname']])
                    ) {
                        $server->executeStatement(
                            'CREATE DATABASE ' . $server->quoteSingleIdentifier($params['dbname']),
                        );
                    }
                    $server->close();
                    self::$created[$params['dbname']] = true;
                }
            }
            $connection = DriverManager::getConnection($params);
        }
        $this->connections[] = $connection;

        return $connection;
    }
}
