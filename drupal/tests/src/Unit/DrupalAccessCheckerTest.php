<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Unit;

use Drupal\collaborate\Security\DrupalAccessChecker;
use Drupal\collaborate\Security\DrupalUser;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use Janalis\Collaborate\Access\DraftAccessCheckerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Security\Core\User\InMemoryUser;

/** The record a draft grant signs: still of its bundle, and still editable by the account. */
#[CoversClass(DrupalAccessChecker::class)]
final class DrupalAccessCheckerTest extends UnitTestCase
{
    private AccountInterface $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = $this->createStub(AccountInterface::class);
    }

    private function checker(?EntityInterface $entity, bool $defined = true): DrupalAccessChecker
    {
        $storage = $this->createStub(EntityStorageInterface::class);
        $storage->method('load')->willReturnCallback(static fn(mixed $id): ?EntityInterface => '7' === $id
            ? $entity
            : null);
        $entities = $this->createStub(EntityTypeManagerInterface::class);
        $entities->method('hasDefinition')->willReturn($defined);
        $entities->method('getStorage')->willReturn($storage);

        return new DrupalAccessChecker($entities);
    }

    private function article(bool $editable, string $bundle = 'article'): EntityInterface
    {
        $entity = $this->createStub(EntityInterface::class);
        $entity->method('bundle')->willReturn($bundle);
        $entity
            ->method('access')
            ->willReturnCallback(
                fn(string $operation, ?AccountInterface $account): bool => (
                    $editable
                    && 'update' === $operation
                    && $account === $this->account
                ),
            );

        return $entity;
    }

    public function testAnExistingRecordNeedsItsBundleAndTheAccountsUpdateAccess(): void
    {
        $user = new DrupalUser($this->account);
        $update = DraftAccessCheckerInterface::UPDATE;
        self::assertTrue($this->checker($this->article(true))->canEditRecord($user, $update, 'node:article', '7'));
        self::assertFalse($this->checker($this->article(false))->canEditRecord($user, $update, 'node:article', '7'));
        self::assertFalse($this->checker($this->article(true, 'page'))->canEditRecord(
            $user,
            $update,
            'node:article',
            '7',
        ));
        self::assertFalse($this->checker($this->article(true))->canEditRecord($user, $update, 'node:article', '8'));
        self::assertFalse($this->checker($this->article(true))->canEditRecord($user, $update, 'node:article', null));
        self::assertFalse($this->checker($this->article(true), false)->canEditRecord(
            $user,
            $update,
            'node:article',
            '7',
        ));
        self::assertFalse($this->checker($this->article(true))->canEditRecord(
            new InMemoryUser('x', null),
            $update,
            'node:article',
            '7',
        ));
    }

    /** A translation's draft is `<entity type>:<bundle>:<langcode>`: its own access decides, the entity's until it is added. */
    public function testATranslationsDraftNeedsTheAccountsAccessToTheTranslation(): void
    {
        $user = new DrupalUser($this->account);
        $update = DraftAccessCheckerInterface::UPDATE;
        foreach ([[true, false], [false, true]] as [$original, $translated]) {
            $entity = $this->createStub(ContentEntityInterface::class);
            $entity->method('bundle')->willReturn('article');
            $entity->method('access')->willReturn($original);
            $entity->method('hasTranslation')->willReturnCallback(static fn(string $code): bool => 'fr' === $code);
            $entity->method('getTranslation')->willReturn($this->article($translated));
            $checker = $this->checker($entity);
            self::assertSame($translated, $checker->canEditRecord($user, $update, 'node:article:fr', '7'));
            self::assertSame($original, $checker->canEditRecord($user, $update, 'node:article:de', '7'));
            self::assertFalse($checker->canEditRecord($user, $update, 'node:page:fr', '7'));
        }
    }

    public function testANewRecordHasNoIdentityYet(): void
    {
        $user = new DrupalUser($this->account);
        $create = DraftAccessCheckerInterface::CREATE;
        self::assertTrue($this->checker(null)->canEditRecord($user, $create, 'node:article', null));
        self::assertFalse($this->checker($this->article(true))->canEditRecord($user, $create, 'node:article', '7'));
    }
}
