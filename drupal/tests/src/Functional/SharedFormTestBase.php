<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\collaborate\Storage\Schema;
use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Draft\DraftJournal;
use Symfony\Component\BrowserKit\AbstractBrowser;

/**
 * A page's shared form, joined and saved as its script does: through the journal, then a post naming its revision.
 *
 * @phpstan-import-type SignedScope from DraftAccess
 * @phpstan-import-type View from DraftJournal
 */
abstract class SharedFormTestBase extends BrowserTestBase
{
    protected $defaultTheme = 'stark';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::default()->install();
    }

    protected function sharedGrant(): string
    {
        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        /** @var array{grant: string} $configuration */
        $configuration = json_decode(
            (string) $form->getAttribute('data-collaborate'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );

        return $configuration['grant'];
    }

    /** @return SignedScope what the page's grant signs */
    protected function grantScope(): array
    {
        /** @var SignedScope */
        return json_decode(
            (string) base64_decode(explode('.', $this->sharedGrant())[0], true),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
    }

    protected function initial(string $name): mixed
    {
        $fields = $this->grantScope()['fields'];
        self::assertArrayHasKey($name, $fields);

        return $fields[$name]['initial'];
    }

    protected function journal(): DraftJournal
    {
        $journal = \Drupal::service(DraftJournal::class);
        self::assertInstanceOf(DraftJournal::class, $journal);

        return $journal;
    }

    /** @return View the page's draft, as joining it answers */
    protected function joinDraft(): array
    {
        $scope = $this->grantScope();

        return $this->journal()->join($scope['id'], $scope['fields'], $scope['requestedAt'] ?? 0.0);
    }

    /**
     * Joins the draft of the page's form and saves the form with one of its buttons, as the page's script does.
     *
     * @param array<string, string|bool|list<string>> $values what the editor changed, by control name
     */
    protected function saveShared(array $values = [], string $button = 'Save'): void
    {
        $this->saveOpened($this->openedPage(), $values, $button);
    }

    /** The page as it is now, to save later: an editor's still open while others save. */
    protected function openedPage(): OpenedPage
    {
        return new OpenedPage($this->client()->getCrawler(), $this->sharedGrant(), $this->grantScope());
    }

    /**
     * Saves a page opened before, whose script followed the draft since.
     *
     * @param array<string, string|bool|list<string>> $values what it shows now, by control name
     */
    protected function saveOpened(OpenedPage $page, array $values = [], string $button = 'Save'): void
    {
        $scope = $page->scope;
        $joined = $this->journal()->join($scope['id'], $scope['fields'], $scope['requestedAt'] ?? 0.0);
        $form = $page->crawler->filter('form[data-collaborate]')->selectButton($button)->form($values);
        $this->client()->request(
            'POST',
            $form->getUri(),
            $form->getPhpValues()
            + [
                '_collaborate_grant' => $page->grant,
                '_collaborate_generation' => (string) $joined['generation'],
                '_collaborate_revision' => (string) $joined['revision'],
            ],
        );
    }

    private function client(): AbstractBrowser
    {
        $driver = $this->getSession()->getDriver();
        self::assertInstanceOf(BrowserKitDriver::class, $driver);
        $client = $driver->getClient();
        self::assertInstanceOf(AbstractBrowser::class, $client);

        return $client;
    }

    protected function storage(string $type): ContentEntityStorageInterface
    {
        $storage = \Drupal::entityTypeManager()->getStorage($type);
        self::assertInstanceOf(ContentEntityStorageInterface::class, $storage);

        return $storage;
    }

    /** The node as stored now. */
    protected function stored(NodeInterface $node): NodeInterface
    {
        $stored = $this->storage('node')->loadUnchanged((int) $node->id());
        self::assertInstanceOf(NodeInterface::class, $stored);

        return $stored;
    }

    /**
     * Adds a field to articles and their form.
     *
     * @param array<string, mixed> $storage the field storage's other values
     * @param array<string, mixed> $field   the field's
     */
    protected function articleField(
        string $name,
        string $type,
        string $widget,
        array $storage = [],
        array $field = [],
    ): void {
        FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type]
        + $storage)->save();
        FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'article'] + $field)->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $displays->getFormDisplay('node', 'article')->setComponent($name, ['type' => $widget])->save();
    }
}
