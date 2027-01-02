<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A node's edit form, shared as a draft with the editors who may collaborate. */
#[RunTestsInSeparateProcesses]
final class EntityFormTest extends SharedFormTestBase
{
    protected static $modules = ['node', 'field', 'datetime', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->config('system.logging')->set('error_level', 'verbose')->save();
        $this->drupalCreateContentType(['type' => 'article']);
    }

    public function testAnEditorWhoCollaboratesGetsTheFormsDraftAndTheLayer(): void
    {
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Shared']);
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']));
        $this->drupalGet($node->toUrl('edit-form'));

        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        $configuration = json_decode(
            (string) $form->getAttribute('data-collaborate'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        $scope = json_decode(
            (string) base64_decode(explode('.', $configuration['grant'])[0], true),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertSame('node:article', $scope['entity']);
        self::assertSame('Shared', $scope['fields']['title[0][value]']['initial']);
        self::assertSame('text', $scope['fields']['title[0][value]']['type']);
        self::assertStringEndsWith('/admin/collaborate/__action__', $configuration['url']);
        self::assertStringContainsString('/node/__record__/edit', $configuration['editUrl']);
        $this->assertSession()->elementExists('css', '[data-collaborate-layer]');
        $this->assertSession()->elementAttributeContains('css', 'body', 'data-collaborate-page', 'node:edit');
        $this->assertSession()->elementExists('css', 'script[type="importmap"]');
    }

    public function testAnEntityAutocompleteStartsFromTheTextItShows(): void
    {
        $author = $this->drupalCreateUser([], 'writer');
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Authored', 'uid' => $author->id()]);
        // Who may administer nodes sees "Authored by", an entity autocomplete.
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'administer nodes',
        ]));
        $this->drupalGet($node->toUrl('edit-form'));

        $field = $this->sharedFields()['uid[0][target_id]'];
        self::assertSame(\sprintf('writer (%s)', $author->id()), $field['initial']);
        self::assertSame('value', $field['type']);
    }

    /** @return array<string, array{initial: mixed, type: string}> the fields the grant of the page's shared form names */
    private function sharedFields(): array
    {
        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        /** @var array{grant: string} $configuration */
        $configuration = json_decode(
            (string) $form->getAttribute('data-collaborate'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        /** @var array{fields: array<string, array{initial: mixed, type: string}>} $scope */
        $scope = json_decode(
            (string) base64_decode(explode('.', $configuration['grant'])[0], true),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );

        return $scope['fields'];
    }

    public function testAPagesRefreshIsAnsweredWithItsConfigurationAlone(): void
    {
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Refreshed']);
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']));

        $json = $this->drupalGet(
            $node->toUrl('edit-form'),
            [],
            ['X-Collaborate-Refresh' => '1', 'Accept' => 'application/json'],
        );
        $refreshed = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($refreshed['configuration']);
        self::assertMatchesRegularExpression('/^[\w-]{20,}$/', $refreshed['tokens']['form_token']);
    }

    public function testAMultiValueFieldsItemsAreACollectionKeptThroughASubmission(): void
    {
        FieldStorageConfig::create([
            'field_name' => 'field_notes',
            'entity_type' => 'node',
            'type' => 'string',
            'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
        ])->save();
        FieldConfig::create(['field_name' => 'field_notes', 'entity_type' => 'node', 'bundle' => 'article'])->save();
        $this->container
            ->get('entity_display.repository')
            ->getFormDisplay('node', 'article')
            ->setComponent('field_notes', ['type' => 'string_textfield'])
            ->save();
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Notes',
            'field_notes' => ['First', 'Second'],
        ]);
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']));
        $this->drupalGet($node->toUrl('edit-form'));

        // The items are named by their keys, Drupal's empty row by its delta.
        $this->assertSession()->elementExists('css', '[data-collaborate-collection="field_notes"]');
        $this->assertSession()->fieldValueEquals('field_notes[p0][value]', 'First');
        $this->assertSession()->fieldValueEquals('field_notes[p1][value]', 'Second');
        $this->assertSession()->fieldExists('field_notes[t2][value]');
        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        $configuration = json_decode(
            (string) $form->getAttribute('data-collaborate'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        $fields = json_decode(
            (string) base64_decode(explode('.', $configuration['grant'])[0], true),
            true,
            flags: \JSON_THROW_ON_ERROR,
        )['fields'];
        self::assertSame(['p0', 'p1'], $fields['field_notes[__collection__]']['initial']);
        self::assertSame(['alive' => true, 'order' => 2, 'recordId' => null], $fields['field_notes[@p1]']['initial']);
        self::assertSame('Second', $fields['field_notes[p1][value]']['initial']);
        self::assertSame('', $fields['field_notes[__name__][value]']['initial']);
        self::assertArrayNotHasKey('field_notes[t2][value]', $fields);

        // A submission under the keys is read back by the deltas the form was built with.
        $this->submitForm([
            'field_notes[p0][value]' => 'First edited',
            'field_notes[p1][value]' => 'Second',
            'field_notes[t2][value]' => 'Third',
        ], 'Save');

        $saved = $this->stored($node);
        self::assertSame(
            ['First edited', 'Second', 'Third'],
            array_column($saved->get('field_notes')->getValue(), 'value'),
        );
    }

    public function testADateStartsFromWhatIsStored(): void
    {
        $this->dateField('field_starts', 'datetime', 'datetime_default');
        $this->dateField('field_day', 'date', 'datetime_default');
        $this->dateField('field_ends', 'datetime', 'datetime_datelist');
        $this->dateField('field_empty', 'datetime', 'datetime_default');
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Dated',
            'field_starts' => '2027-03-14T01:30:00',
            'field_day' => '2027-03-15',
            'field_ends' => '2027-03-16T02:45:00',
        ]);
        // Who may administer nodes sees "Authored on".
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'administer nodes',
        ]));
        $this->drupalGet($node->toUrl('edit-form'));

        $fields = $this->grantScope()['fields'];
        foreach ([
            'field_starts[0][value][date]',
            'field_starts[0][value][time]',
            'field_day[0][value][date]',
            'field_empty[0][value][date]',
            'created[0][value][date]',
            'created[0][value][time]',
        ] as $name) {
            // What the control shows, which the page's script writes into it on joining.
            $this->assertSession()->fieldValueEquals($name, (string) $fields[$name]['initial']);
        }
        self::assertNotSame('', $fields['field_starts[0][value][date]']['initial']);
        self::assertNotSame('', $fields['created[0][value][date]']['initial']);
        self::assertSame('', $fields['field_empty[0][value][date]']['initial']);
        self::assertSame('2027', $fields['field_ends[0][value][year]']['initial']);
        self::assertSame('3', $fields['field_ends[0][value][month]']['initial']);

        // A draft from before its dates had a value holds none: joined again, it takes the stored ones.
        $scope = $this->grantScope();
        $blank = [];
        foreach ($scope['fields'] as $name => $field) {
            $blank[$name] = 'drupal-date:1' === ($field['schema'] ?? null)
                ? ['type' => 'value', 'initial' => null, 'formName' => $name]
                : $field;
        }
        $this->journal()->join($scope['id'], $blank, $scope['requestedAt'] ?? 0.0);
        $joined = $this->joinDraft();
        self::assertSame([], $joined['conflicts']);
        self::assertSame(
            $fields['field_starts[0][value][date]']['initial'],
            $joined['fields']['field_starts[0][value][date]']['value'],
        );

        // A save leaves the next page nothing to reconcile, whichever date changed.
        $this->saveShared([
            'field_day[0][value][date]' => '2027-04-01',
            'field_ends[0][value][month]' => '5',
            'field_starts[0][value][date]' => '',
            'field_starts[0][value][time]' => '',
        ]);
        $saved = $this->stored($node);
        self::assertSame('2027-04-01', $saved->get('field_day')->value);
        self::assertStringStartsWith('2027-05-16', (string) $saved->get('field_ends')->value);
        self::assertTrue($saved->get('field_starts')->isEmpty());
        self::assertEquals($node->getCreatedTime(), $saved->getCreatedTime());
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    public function testADateShownAgainAfterAnErrorIsStillTheStoredOnes(): void
    {
        $this->dateField('field_day', 'date', 'datetime_default');
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Dated', 'field_day' => '2027-03-15']);
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']));
        $this->drupalGet($node->toUrl('edit-form'));
        $this->submitForm(['title[0][value]' => '', 'field_day[0][value][date]' => '2027-06-01'], 'Save');

        self::assertSame('2027-03-15', $this->initial('field_day[0][value][date]'));
    }

    /** Drupal shows a time in each editor's own time zone: one value in the draft would be two moments. */
    public function testATimeIsSharedInTheSitesTimeZoneAlone(): void
    {
        $this->config('system.date')->set('timezone.user.configurable', true)->save();
        $this->dateField('field_starts', 'datetime', 'datetime_default');
        $this->dateField('field_day', 'date', 'datetime_default');
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Dated',
            'field_starts' => '2027-03-14T01:30:00',
            'field_day' => '2027-03-15',
        ]);
        $traveler = $this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']);
        $traveler->set('timezone', 'America/New_York')->save();
        $this->drupalLogin($traveler);
        $this->drupalGet($node->toUrl('edit-form'));

        $fields = $this->grantScope()['fields'];
        self::assertArrayNotHasKey('field_starts[0][value][date]', $fields);
        self::assertArrayNotHasKey('field_starts[0][value][time]', $fields);
        self::assertSame('2027-03-15', $fields['field_day[0][value][date]']['initial']);
        // Left out, it keeps what the page shows.
        $this->assertSession()->fieldValueNotEquals('field_starts[0][value][date]', '');
        $this->saveShared(['title[0][value]' => 'Kept']);
        $saved = $this->stored($node);
        self::assertSame('Kept', $saved->label());
        self::assertSame('2027-03-14T01:30:00', $saved->get('field_starts')->value);
    }

    /** "Authored on" starts at the present second: each page of an invitation opens with its own. */
    public function testANewEntitysPresentTimeIsNoFieldOfItsDraft(): void
    {
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'create article content',
            'access content',
            'administer nodes',
        ]));
        $this->drupalGet('node/add/article');

        $this->assertSession()->fieldValueNotEquals('created[0][value][date]', '');
        self::assertArrayNotHasKey('created[0][value][date]', $this->grantScope()['fields']);
        self::assertArrayNotHasKey('created[0][value][time]', $this->grantScope()['fields']);
        $this->saveShared(['title[0][value]' => 'Created together']);
        self::assertNotFalse($this->drupalGetNodeByTitle('Created together'));
    }

    private function dateField(string $name, string $type, string $widget): void
    {
        $this->articleField($name, 'datetime', $widget, ['settings' => ['datetime_type' => $type]]);
    }

    public function testAnEditorWhoMayNotCollaborateEditsWithoutADraft(): void
    {
        $node = $this->drupalCreateNode(['type' => 'article']);
        $this->drupalLogin($this->drupalCreateUser(['edit any article content', 'access content']));
        $this->drupalGet($node->toUrl('edit-form'));

        $this->assertSession()->elementNotExists('css', 'form[data-collaborate]');
        $this->assertSession()->elementNotExists('css', '[data-collaborate-layer]');
    }
}
