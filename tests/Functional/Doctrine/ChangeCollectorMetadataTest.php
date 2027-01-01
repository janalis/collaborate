<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Functional\Doctrine;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Mapping\ToManyAssociationMapping;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\UnitOfWork;
use Gedmo\Translatable\Entity\MappedSuperclass\AbstractTranslation;
use Janalis\Collaborate\Access\RoleDraftAccessChecker;
use Janalis\Collaborate\Doctrine\ChangeCollector;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Draft\RecordId;
use Janalis\Collaborate\Gedmo\TranslationMapper;
use Janalis\Collaborate\Hub\Topics;
use Janalis\Collaborate\Identity\SecurityCollaboratorProvider;
use Janalis\Collaborate\Tests\Fixtures\Doctrine\Folder;
use Janalis\Collaborate\Tests\Fixtures\Draft\Article;
use Janalis\Collaborate\Tests\Fixtures\Draft\ArticleTranslation;
use Janalis\Collaborate\Tests\Fixtures\Draft\Category;
use Janalis\Collaborate\Tests\Fixtures\Draft\Publication;
use Janalis\Collaborate\Tests\Fixtures\Draft\Section;
use Janalis\Collaborate\Tests\Fixtures\Draft\Setting;
use Janalis\Collaborate\Tests\Fixtures\Draft\Tag;
use Janalis\Collaborate\Tests\Fixtures\Draft\Tagging;
use Janalis\Collaborate\Tests\Fixtures\RecordKey;
use Janalis\Collaborate\Updates\SavedChanges;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** The entities and records a write names, computed from a real Doctrine mapping. */
#[CoversClass(ChangeCollector::class)]
#[UsesClass(DraftAccess::class)]
#[UsesClass(TranslationMapper::class)]
#[UsesClass(Topics::class)]
#[UsesClass(RecordId::class)]
#[CoversClass(SavedChanges::class)]
final class ChangeCollectorMetadataTest extends TestCase
{
    private static ?EntityManagerInterface $em = null;

    private static function em(): EntityManagerInterface
    {
        if (null === self::$em) {
            $configuration = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/Fixtures/Draft'], true);
            $configuration->enableNativeLazyObjects(true);
            self::$em = new EntityManager(DriverManager::getConnection([
                'driver' => 'pdo_sqlite',
                'memory' => true,
            ]), $configuration);
        }

        return self::$em;
    }

    private function access(): DraftAccess
    {
        return new DraftAccess(
            'secret',
            true,
            new Topics(),
            new SecurityCollaboratorProvider(),
            new RoleDraftAccessChecker(),
        );
    }

    /**
     * @param list<object>                 $updates
     * @param list<PersistentCollection<array-key, object>> $collections
     * @param \WeakMap<object, mixed>      $ids         the stored entities and their ids
     * @param array<string, mixed>         $changes
     * @param list<PersistentCollection<array-key, object>> $deletions
     *
     * @return Request the request the collector wrote to
     */
    private function flush(
        array $updates,
        array $collections = [],
        \WeakMap $ids = new \WeakMap(),
        array $changes = [],
        array $deletions = [],
        int $depth = 2,
    ): Request {
        $request = Request::create('/admin/article/1/edit');
        $requests = new RequestStack();
        $requests->push($request);
        new ChangeCollector(
            $this->access(),
            $requests,
            ['enabled' => true, 'association_depth' => $depth],
            new TranslationMapper(),
        )->onFlush($this->event(
            updates: $updates,
            collections: $collections,
            ids: $ids,
            changes: $changes,
            deletions: $deletions,
        ));

        return $request;
    }

    /**
     * A flush of a unit of work holding these scheduled writes, on the fixtures' real mapping.
     *
     * @param list<object>                                  $insertions
     * @param list<object>                                  $updates
     * @param list<PersistentCollection<array-key, object>> $collections
     * @param \WeakMap<object, mixed>                       $ids         the stored entities and their ids
     * @param array<string, mixed>                          $changes     the change set of every entity not in `$changeSets`, `name` changed
     * @param list<PersistentCollection<array-key, object>> $deletions
     * @param \WeakMap<object, array<string, mixed>>        $changeSets  the change sets of given entities
     */
    private function event(
        array $insertions = [],
        array $updates = [],
        array $collections = [],
        \WeakMap $ids = new \WeakMap(),
        array $changes = [],
        array $deletions = [],
        \WeakMap $changeSets = new \WeakMap(),
    ): OnFlushEventArgs {
        $real = self::em();
        $uow = $this->createStub(UnitOfWork::class);
        $uow->method('getScheduledEntityInsertions')->willReturn($insertions);
        $uow->method('getScheduledEntityUpdates')->willReturn($updates);
        $uow->method('getScheduledEntityDeletions')->willReturn([]);
        $uow->method('getScheduledCollectionUpdates')->willReturn($collections);
        $uow->method('getScheduledCollectionDeletions')->willReturn($deletions);
        $uow->method('getEntityChangeSet')->willReturnCallback(
            static fn(object $entity): array => $changeSets[$entity] ?? ($changes + ['name' => ['old', 'new']]),
        );
        $uow->method('isInIdentityMap')->willReturnCallback(static fn(object $entity): bool => isset($ids[$entity]));
        $uow->method('getEntityIdentifier')->willReturnCallback(static fn(object $entity): array => (
            \is_array($ids[$entity]) ? $ids[$entity] : ['id' => $ids[$entity]]
        ));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);
        $em->method('getClassMetadata')->willReturnCallback($real->getClassMetadata(...));
        $em->method('getMetadataFactory')->willReturn($real->getMetadataFactory());

        return new OnFlushEventArgs($em);
    }

    /**
     * @param array{enabled?: bool, association_depth?: int} $options
     *
     * @return array{ChangeCollector, Request} a collector with the given configuration, and the admin request it writes to
     */
    private function collector(array $options = ['enabled' => true], bool $drafts = false): array
    {
        $request = Request::create('/admin/article/1/edit');
        $requests = new RequestStack();
        $requests->push($request);

        return [new ChangeCollector($this->access(), $requests, $options, new TranslationMapper(), $drafts), $request];
    }

    /**
     * @param list<object> $updates
     *
     * @return list<string>
     */
    private function affected(array $updates, int $depth = 2): array
    {
        return self::data($this->flush($updates, depth: $depth));
    }

    /**
     * @param list<object>                                  $updates
     * @param list<PersistentCollection<array-key, object>> $collections
     * @param \WeakMap<object, mixed>                       $ids
     * @param array<string, mixed>                          $changes
     * @param list<PersistentCollection<array-key, object>> $deletions
     *
     * @return list<string>
     */
    private function records(
        array $updates,
        array $collections,
        \WeakMap $ids,
        array $changes = [],
        array $deletions = [],
    ): array {
        return SavedChanges::recordDrafts($this->flush($updates, $collections, $ids, $changes, $deletions));
    }

    /**
     * The classes a flush recorded, each from the short name the pages carry: the fixtures' short names are distinct.
     *
     * @return list<string>
     */
    private static function data(Request $request): array
    {
        $classes = [];
        foreach ([
            Folder::class,
            Article::class,
            ArticleTranslation::class,
            Category::class,
            Publication::class,
            Section::class,
            Setting::class,
            Tag::class,
            Tagging::class,
        ] as $class) {
            $classes[basename(str_replace('\\', '/', $class))] = $class;
        }

        return array_map(
            static fn(string $name): string => $classes[$name] ?? $name,
            SavedChanges::dataNames($request),
        );
    }

    /** @return list<string> */
    private function drafts(string $id, string ...$classes): array
    {
        $access = $this->access();

        return array_values(array_map(static fn(string $class): string => $access->draftId($class, $id), $classes));
    }

    /**
     * @param class-string $owner
     *
     * @return PersistentCollection<array-key, object>
     */
    private function collection(
        string $owner,
        string $field,
        string $element,
        object $of,
        array $elements,
    ): PersistentCollection {
        $em = self::em();
        /** @var PersistentCollection<array-key, object> $collection */
        $collection = new PersistentCollection($em, $em->getClassMetadata($element), new ArrayCollection($elements));
        $mapping = $em->getClassMetadata($owner)->getAssociationMapping($field);
        self::assertInstanceOf(ToManyAssociationMapping::class, $mapping);
        $collection->setOwner($of, $mapping);
        $collection->takeSnapshot();

        return $collection;
    }

    public function testEveryManagerAnswersForItsOwnMapping(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/Fixtures/Doctrine'], true);
        $configuration->enableNativeLazyObjects(true);
        $other = new EntityManager(DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]), $configuration);
        $other->getUnitOfWork()->scheduleForInsert(new Folder());
        [$collector, $request] = $this->collector(['enabled' => true, 'association_depth' => 1]);

        // A worker's first flush is the other manager's, which does not map the articles' join entity.
        $collector->onFlush(new OnFlushEventArgs($other));
        self::assertNotContains(Tagging::class, self::data($request));
        $collector->onFlush($this->event(updates: [new Tag()]));

        self::assertContains(Tagging::class, self::data($request));
    }

    public function testATagChangeReachesTheArticlesListingItButNotUnrelatedLists(): void
    {
        $affected = $this->affected([new Tag()]);

        self::assertContains(Tag::class, $affected);
        // Articles list their tags through the Tagging join entity.
        self::assertContains(Article::class, $affected);
        self::assertNotContains(Setting::class, $affected);
        // One association away, the join entity is all a tag reaches.
        $near = $this->affected([new Tag()], 1);
        self::assertContains(Tagging::class, $near);
        self::assertNotContains(Article::class, $near);
    }

    public function testATranslationChangesItsObjectAndAnArticleItsPublicationHierarchy(): void
    {
        $translation = new ArticleTranslation();
        $translation->setObjectClass(Article::class);
        self::assertContains(Article::class, $this->affected([$translation]));
        self::assertContains(Publication::class, $this->affected([new Article()]));
        // A parent class reaches its subclasses' lists as well.
        self::assertContains(Section::class, $this->affected([new Category()]));
    }

    public function testACollectionChangeConcernsItsOwnerAndItsElements(): void
    {
        $affected = self::data($this->flush([], [$this->collection(
            Article::class,
            'taggings',
            Tagging::class,
            new Article(),
            [],
        )]));

        self::assertContains(Article::class, $affected);
        self::assertContains(Tagging::class, $affected);
    }

    public function testAnEntryNotifiesTheRecordsOfItsParentsBeforeAndAfterButNotItself(): void
    {
        $before = new Article();
        $after = new Article();
        $tag = new Tag();
        $entry = new Tagging($after, $tag);
        $ids = new \WeakMap();
        $ids[$before] = 7;
        $ids[$after] = 8;
        $ids[$tag] = 3;

        self::assertEqualsCanonicalizing(
            [
                ...$this->drafts('8', Article::class, Publication::class),
                ...$this->drafts('3', Tag::class),
                ...$this->drafts('7', Article::class, Publication::class),
            ],
            $this->records([$entry], [], $ids, ['article' => [$before, $after]]),
        );
    }

    public function testATranslationNotifiesItsObjectsRecordAndAnUnsavedEntityNone(): void
    {
        $translation = new ArticleTranslation();
        $translation->setObjectClass(Article::class);
        // A hydrated translation holds its object's id as the column type, not the declared string.
        new \ReflectionProperty(AbstractTranslation::class, 'foreignKey')->setValue($translation, 5);

        self::assertSame(
            $this->drafts('5', Article::class, Publication::class),
            $this->records([$translation], [], new \WeakMap()),
        );
        self::assertSame([], $this->records([new Tag()], [], new \WeakMap()));
    }

    public function testAManyToManyChangeNotifiesBothSides(): void
    {
        $article = new Article();
        $kept = new Section();
        $added = new Section();
        $other = new Section();
        $collection = $this->collection(Article::class, 'categories', Category::class, $article, [$kept]);
        $collection->add($added);
        $collection->add($other);
        $ids = new \WeakMap();
        $ids[$article] = 11;
        $ids[$kept] = 12;
        $ids[$added] = 13;
        $ids[$other] = 15;

        self::assertEqualsCanonicalizing(
            [
                ...$this->drafts('13', Section::class, Category::class),
                ...$this->drafts('15', Section::class, Category::class),
                ...$this->drafts('11', Article::class, Publication::class),
            ],
            $this->records([], [$collection], $ids),
        );
    }

    public function testADeletedCollectionNotifiesItsFormerElementsAndSkipsCompositeKeys(): void
    {
        $article = new Article();
        $section = new Section();
        $composite = new Section();
        $collection = $this->collection(
            Article::class,
            'categories',
            Category::class,
            $article,
            ['stray', $section, $composite],
        );
        $ids = new \WeakMap();
        $ids[$article] = 11;
        $ids[$section] = 14;
        $ids[$composite] = ['a' => 1, 'b' => 2];

        self::assertEqualsCanonicalizing(
            [
                ...$this->drafts('14', Section::class, Category::class),
                ...$this->drafts('11', Article::class, Publication::class),
            ],
            $this->records([], [], $ids, deletions: [$collection]),
        );
    }

    public function testAValueObjectKeyIsItsString(): void
    {
        $article = new Article();
        $uuid = new Section();
        $collection = $this->collection(Article::class, 'categories', Category::class, $article, [$uuid]);
        $ids = new \WeakMap();
        $ids[$article] = 11;
        $ids[$uuid] = new RecordKey('0193a6c4-8f2e-7c1a-9b3d-5e6f7a8b9c0d');

        self::assertEqualsCanonicalizing(
            [
                ...$this->drafts('0193a6c4-8f2e-7c1a-9b3d-5e6f7a8b9c0d', Section::class, Category::class),
                ...$this->drafts('11', Article::class, Publication::class),
            ],
            $this->records([], [], $ids, deletions: [$collection]),
        );
    }

    public function testAnOutboundAssociationReachesItsTarget(): void
    {
        // Nothing but a tagging lists tags: a tag is one of its associations' targets, never its source.
        self::assertContains(Tag::class, $this->affected([new Tagging()], 1));
        self::assertContains(Article::class, $this->affected([new Tagging()], 1));
    }

    public function testWithoutConfigurationNothingIsCollected(): void
    {
        $request = Request::create('/admin/article/1/edit');
        $requests = new RequestStack();
        $requests->push($request);
        new ChangeCollector($this->access(), $requests)->onFlush($this->event(updates: [new Tag()]));

        self::assertFalse(SavedChanges::hasData($request));
        self::assertSame([], SavedChanges::recordDrafts($request));
    }

    public function testByDefaultAChangeReachesTwoAssociationsAwayAndAnUpdatedAtAloneIsNoise(): void
    {
        [$collector, $request] = $this->collector();
        $collector->onFlush($this->event(updates: [new Tag()]));
        $affected = self::data($request);

        self::assertContains(Article::class, $affected);
        // Three associations away: tag, tagging, article, category.
        self::assertNotContains(Category::class, $affected);

        [$collector, $request] = $this->collector();
        $stamped = new \WeakMap();
        $tag = new Tag();
        $stamped[$tag] = ['updatedAt' => [null, 'now']];
        $collector->onFlush($this->event(updates: [$tag], changeSets: $stamped));
        self::assertFalse(SavedChanges::hasData($request));
    }

    public function testInsertedEntitiesAreCollected(): void
    {
        [$collector, $request] = $this->collector();
        $collector->onFlush($this->event(insertions: [new Setting()]));

        self::assertContains(Setting::class, self::data($request));
    }

    public function testEveryEntityOfAFlushIsCollectedAfterNoiseAndTranslations(): void
    {
        $noise = new Tag();
        $tag = new Tag();
        $translation = new ArticleTranslation();
        $translation->setObjectClass(Article::class);
        new \ReflectionProperty(AbstractTranslation::class, 'foreignKey')->setValue($translation, 5);
        $setting = new Setting();
        $ids = new \WeakMap();
        $ids[$tag] = 3;
        $ids[$setting] = 9;
        $changeSets = new \WeakMap();
        $changeSets[$noise] = ['updatedAt' => [null, 'now']];
        [$collector, $request] = $this->collector();

        $collector->onFlush($this->event(
            updates: [$noise, $tag, $translation, $setting],
            ids: $ids,
            changeSets: $changeSets,
        ));

        self::assertSame(
            [Tag::class, Article::class, Setting::class],
            array_values(array_intersect([Tag::class, Article::class, Setting::class], self::data($request))),
        );
        self::assertEqualsCanonicalizing(
            [
                ...$this->drafts('3', Tag::class),
                ...$this->drafts('5', Article::class, Publication::class),
                ...$this->drafts('9', Setting::class),
            ],
            SavedChanges::recordDrafts($request),
        );
    }

    public function testAParentMappedAfterAToManyAssociationIsNotified(): void
    {
        $article = new Article();
        $folder = new Folder($article);
        $ids = new \WeakMap();
        $ids[$article] = 4;
        self::assertSame(
            ['tags', 'article'],
            array_keys(self::em()->getClassMetadata(Folder::class)->getAssociationMappings()),
        );

        self::assertSame($this->drafts('4', Article::class, Publication::class), $this->records([$folder], [], $ids));
    }

    public function testAnEntryMovedOutOfItsParentNotifiesTheFormerOne(): void
    {
        $before = new Article();
        $ids = new \WeakMap();
        $ids[$before] = 7;

        self::assertSame(
            $this->drafts('7', Article::class, Publication::class),
            $this->records([new Tagging()], [], $ids, ['article' => [$before, null]]),
        );
    }

    public function testFlushesOfOneRequestAddUpTheirRecords(): void
    {
        $first = new Tag();
        $second = new Tag();
        $ids = new \WeakMap();
        $ids[$first] = 1;
        $ids[$second] = 2;
        [$collector, $request] = $this->collector();

        $collector->onFlush($this->event(updates: [$first], ids: $ids));
        $collector->onFlush($this->event(updates: [$second], ids: $ids));

        self::assertSame(
            [...$this->drafts('1', Tag::class), ...$this->drafts('2', Tag::class)],
            SavedChanges::recordDrafts($request),
        );
    }

    public function testAStringIdNamesARecordAndAnyOtherScalarNone(): void
    {
        $uuid = new Tag();
        $float = new Tag();
        $ids = new \WeakMap();
        $ids[$uuid] = 'uuid-1';
        $ids[$float] = 1.5;

        self::assertSame($this->drafts('uuid-1', Tag::class), $this->records([$uuid, $float], [], $ids));
    }
}
