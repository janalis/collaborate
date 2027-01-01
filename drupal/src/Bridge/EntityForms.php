<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Datetime\Element\Datelist;
use Drupal\Core\Datetime\Element\Datetime;
use Drupal\Core\Entity\ContentEntityFormInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\EventSubscriber\MainContentViewSubscriber;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\OptGroup;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\Core\Url;
use Janalis\Collaborate\Access\DraftAccessCheckerInterface;
use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Draft\DraftConflictException;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\DraftSave;
use Janalis\Collaborate\Draft\FieldDefinitions;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Identity\CollaboratorProviderInterface;
use Janalis\Collaborate\Security\Collaborator;
use Janalis\Collaborate\Security\CurrentUserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Shares Drupal's content entity forms as drafts: the field schema of the form Form API built (each control by its
 * `name`), the `data-collaborate` attribute on the form and `data-collaborate-row` on each item, the locked save a
 * signed submission begins when it validates and completes once the entity is saved, and the configuration a
 * page's refresh asks for.
 *
 * A draft's class is {@see draftClass()}'s; a record's id its entity's. A multi-value field's items are a
 * collection's entries, keyed by {@see ItemKeys}.
 *
 * @phpstan-import-type Scope from DraftAccess
 * @phpstan-import-type SchemaField from \Janalis\Collaborate\Draft\DraftJournal
 * @phpstan-import-type Configuration from FormDraft
 *
 * @phpstan-type Sharing array{user: UserInterface, entity: ContentEntityInterface, request: Request, record: array{entity: object, class: string, new: bool, id: string|null, draft: string|null}, permission: 'create'|'update'}
 */
final class EntityForms
{
    /** The request attribute the page's form leaves its configuration under, for a refresh to answer. */
    public const string REFRESH = '_collaborate_refresh';

    /** The form state value marking the build of a record's form, describing it for a save. */
    private const string RECORD = 'collaborate_record';

    /** Form API's controls a draft edits as plain text. */
    private const array TEXT = ['textfield', 'textarea', 'email', 'url', 'tel', 'search', 'machine_name'];

    /** The bytes a grant holds of its controls' options, of the 2 MiB a request may have. */
    private const int MAX_OPTIONS = 262_144;

    /** Form API's controls a draft edits by value. */
    private const array VALUE = [
        'number',
        'select',
        'checkbox',
        'radio',
        'date',
        'datetime',
        'time',
        'range',
        'color',
        'entity_autocomplete',
        'language_select',
        'weight',
    ];

    /** Form API's dates, whose controls name no default of their own. */
    private const array DATES = ['datetime', 'datelist'];

    /** A date's controls: a draft kept from before they had a value of their own takes the record's. */
    private const string DATE_SCHEMA = 'drupal-date:1';

    /** A select's or radios' choice, as its control tells it: a clean draft kept from before takes the record's. */
    private const string CHOICE_SCHEMA = 'drupal-choice:1';

    /** A number's text: a clean draft kept from before takes the record's. */
    private const string NUMBER_SCHEMA = 'drupal-number:1';

    /** The option core's widgets add for no choice. */
    private const string NONE = '_none';

    /** The form state value naming the controls that started at the present second, which a rebuild submits. */
    private const string PRESENT = 'collaborate_present';

    /** The form state value keeping the lists its builds left out. */
    private const string SHARED = 'collaborate_shared';

    /** Form API's own values, never a field of the entity. */
    private const array INTERNAL = ['form_build_id', 'form_token', 'form_id', 'op', 'changed'];

    /** An id no route requirement refuses, replaced by `__record__` in the edit URL. */
    private const int PLACEHOLDER = 2_147_483_646;

    /** @var list<string> */
    private readonly array $sensitive;

    /** The entity form a description is of: the prototypes of its paragraphs are built on it. */
    private ?ContentEntityFormInterface $form = null;

    /** @var array<string, bool> false for each list a build of the form left out */
    private array $shared = [];

    /** @var list<string> */
    private readonly array $rich;

    /**
     * @param array{rich_text?: array{block_prefixes?: list<string>, ...}, sensitive_fields?: list<string>, ...} $options
     *   the `collaborate.drafts` configuration: rich text is shared when `text_format` is a block prefix
     */
    public function __construct(
        private readonly FormDraft $drafts,
        private readonly DraftAccess $access,
        private readonly CurrentUserInterface $users,
        private readonly CollaboratorProviderInterface $collaborators,
        private readonly DraftAccessCheckerInterface $checker,
        private readonly DraftSave $save,
        private readonly RequestStack $requests,
        private readonly CsrfTokenGenerator $tokens,
        private readonly EntityTypeManagerInterface $entities,
        private readonly EntityRepositoryInterface $repository,
        private readonly FormBuilderInterface $builder,
        private readonly DraftJournal $journal,
        private readonly LoadedRecord $loaded,
        array $options = [],
        private readonly string $role = 'use collaborate',
        private readonly string $editorVersion = 'drupal',
    ) {
        $this->rich = $options['rich_text']['block_prefixes'] ?? [];
        $this->sensitive = array_map(static fn(string $name): string => strtolower(str_replace(
            ['_', '-'],
            '',
            $name,
        )), $options['sensitive_fields'] ?? CollaborateBundle::SENSITIVE_FIELDS);
    }

    /**
     * The class of an entity's draft: `<entity type>:<bundle>`, and `:<langcode>` for a translation, whose form holds
     * values of its own. The original's names no language: its draft is the one it had before it was translated.
     */
    public static function draftClass(EntityInterface $entity): string
    {
        $class = $entity->getEntityTypeId() . ':' . $entity->bundle();

        return $entity->isNew() || !$entity instanceof TranslatableInterface || $entity->isDefaultTranslation()
            ? $class
            : $class . ':' . $entity->language()->getId();
    }

    /** Hooks a content entity's add or edit form: its handlers, and the description once Form API built it. */
    public function alter(array &$form, FormStateInterface $state): void
    {
        $object = $state->getFormObject();
        if (!$this->access->enabled || !$object instanceof ContentEntityFormInterface) {
            return;
        }
        if (!\in_array($object->getOperation(), ['default', 'edit', 'add'], true)) {
            return;
        }
        // A comment is its author's alone, written on the page of what it is about.
        if ('comment' === $object->getEntity()->getEntityTypeId()) {
            return;
        }
        $form[LoadedRecord::CONTROL] = ['#type' => 'hidden', '#value' => ''];
        // First of the process callbacks: the items the page submitted under their keys go back to their deltas.
        $form['#process'] ??= [];
        array_unshift($form['#process'], [ItemKeys::class, 'onProcess']);
        $form['#after_build'][] = [self::class, 'onAfterBuild'];
        // First of the validators: a draft that changed meanwhile sends the editor back before the others run.
        array_unshift($form['#validate'], [self::class, 'onValidate']);
        if (\is_array($form['actions'] ?? null)) {
            $form['actions'] = self::completing($form['actions']);
        }
        // The bar's Save stands for the form's own, not for the first button of the form (an image's Upload).
        if (isset($form['actions']['submit'])) {
            $form['actions']['submit']['#attributes']['data-collaborate-submitter'] = '';
        }
    }

    /**
     * The form's actions, every one that saves completing the draft: a term's "Save and go to list" and a block's
     * "Save and configure" too.
     */
    private static function completing(array $actions): array
    {
        foreach (self::elements($actions) as $name => $action) {
            $submit = \is_array($action['#submit'] ?? null) ? $action['#submit'] : [];
            $known = [] !== $submit && \in_array($name, ['submit', 'publish', 'unpublish'], true);
            if ($known || \in_array('::save', $submit, true)) {
                $actions[$name] = ['#submit' => [...$submit, [self::class, 'onSubmit']]] + $action;
            }
        }

        return $actions;
    }

    /**
     * Form API's callbacks: a form's state is serialized with the form, the service it reaches is not.
     *
     * @return array<array-key, mixed>
     */
    public static function onAfterBuild(array $form, FormStateInterface $state): array
    {
        return self::service()->afterBuild($form, $state);
    }

    public static function onValidate(array &$form, FormStateInterface $state): void
    {
        self::service()->validate($form, $state);
    }

    public static function onSubmit(array &$form, FormStateInterface $state): void
    {
        self::service()->submitted($form, $state);
    }

    private static function service(): self
    {
        $service = \Drupal::service(self::class);
        \assert($service instanceof self);

        return $service;
    }

    /** @return array<array-key, mixed> */
    public function afterBuild(array $form, FormStateInterface $state): array
    {
        if (true === $state->get(self::RECORD)) {
            ItemKeys::rename($form);

            return $form;
        }
        $sharing = $this->sharing($state);
        if (null === $sharing) {
            return $form;
        }
        $object = $state->getFormObject();
        $this->form = $object instanceof ContentEntityFormInterface ? $object : null;
        ItemKeys::rename($form);
        if (($sharing['record']['new'] || $sharing['entity']->isNewTranslation()) && !$state->has(self::PRESENT)) {
            $state->set(self::PRESENT, self::present($form));
        }
        $this->recall($state);
        $scope = $this->scope($form, $sharing, self::names($state));
        $state->set(self::SHARED, $this->shared);
        $state->set('collaborate_scope', $scope);
        $form[LoadedRecord::CONTROL] =
            ['#value' => $this->loaded->posted($sharing['entity'], $form, $this->fields($form), $state)]
            + (array) ($form[LoadedRecord::CONTROL] ?? []);
        $configuration = $this->drafts->configuration(
            $scope,
            $sharing['user'],
            $sharing['request'],
            $this->editUrl($sharing['entity']),
        );
        if (null === $configuration) {
            return $form;
        }
        $form['#attributes']['data-collaborate'] = json_encode($configuration, \JSON_THROW_ON_ERROR);
        self::mark($form, $scope['fields']);
        if ($scope['new'] && \is_string($scope['draft'])) {
            $action = \is_string($form['#action'] ?? null) ? $form['#action'] : '';
            // The page's own address, which Drupal writes into the form last: its query would follow the draft's.
            if ('' === $action || isset($form['#attached']['placeholders'][$action])) {
                $action = self::address($sharing['request']);
            }
            $form['#action'] = FormDraft::action($action, $scope['draft']) ?? $action;
        }
        $sharing['request']->attributes->set(self::REFRESH, [
            'configuration' => $configuration,
            // The page renders its token as a placeholder Drupal fills in last: the refresh answers the token itself.
            'tokens' => isset($form['form_token']) && \is_string($form['#token'] ?? null)
                ? ['form_token' => $this->tokens->get($form['#token'])]
                : [],
        ]);
        $form['#attached']['library'][] = 'collaborate/drupal';
        // Plain text fields follow the draft on CKEditor 5's model: its build, whether or not a field edits rich text.
        $form['#attached']['library'][] = 'core/ckeditor5';

        return $form;
    }

    /** What the form's earlier builds left out, kept with its state by the server. */
    private function recall(FormStateInterface $state): void
    {
        /** @var array<string, bool>|null $shared */
        $shared = $state->get(self::SHARED);
        $this->shared = $shared ?? [];
    }

    /** The page's address, without what Drupal's AJAX adds to it. */
    private static function address(Request $request): string
    {
        $query = http_build_query(array_diff_key($request->query->all(), [
            FormBuilderInterface::AJAX_FORM_REQUEST => true,
            MainContentViewSubscriber::WRAPPER_FORMAT => true,
        ]));

        // One slash: two would name another host.
        return '/' . ltrim($request->getBaseUrl() . $request->getPathInfo(), '/') . ('' === $query ? '' : '?' . $query);
    }

    /** Begins the locked save of a signed submission, before the entity is built from it. */
    public function validate(array &$form, FormStateInterface $state): void
    {
        $sharing = $this->sharing($state);
        $scope = $state->get('collaborate_scope');
        if (null === $sharing || !\is_array($scope) || $state->getErrors()) {
            return;
        }
        // A plain submission, of a page whose script did not join the draft: there is nothing to compare.
        if (!$sharing['request']->request->has('_collaborate_grant')) {
            return;
        }
        /** @var Scope $scope */
        $object = $state->getFormObject();
        \assert($object instanceof ContentEntityFormInterface);
        $this->form = $object;
        $this->recall($state);
        // The form as submitted: what its controls hold, its items under their keys.
        $submitted = array_diff_key($this->fields($form, fresh: true), self::names($state));
        $signed = $this->signed($sharing);
        // The save compares the record with what the draft last saw of it: the form the record builds now.
        $stored = $this->record($object, $state);
        $record = null === $stored ? $signed : $this->fields($stored['form']);
        $this->drafts->begin(
            $sharing['request'],
            $sharing['user'],
            ['fields' => $record] + $scope,
            fn(): array => $this->savedValues($record, $submitted, $object->getEntity(), $signed),
        );
        if (null !== ($stored['entity'] ?? null)) {
            $this->loaded->resume($object, $state, $stored['entity'], $stored['form'], $record);
        }
    }

    /** The entity is saved: the draft's checkpoint waits for the response. */
    public function submitted(array &$form, FormStateInterface $state): void
    {
        $object = $state->getFormObject();
        if ($object instanceof ContentEntityFormInterface) {
            $this->save->completed($object->getEntity());
        }
    }

    /**
     * The record as stored, and the form a page opening it now would show: the submitted form's own
     * defaults are what its last rebuild ("Add another item") was submitted with. Null for a new entity, or a
     * translation being added, which is not stored yet.
     *
     * @return array{entity: ContentEntityInterface|null, form: array<array-key, mixed>}|null its entity null once deleted
     */
    private function record(ContentEntityFormInterface $object, FormStateInterface $submitted): ?array
    {
        $entity = $object->getEntity();
        if (!$entity instanceof ContentEntityInterface) {
            return ['entity' => null, 'form' => []];
        }
        if ($entity->isNew()) {
            return null;
        }
        // The entities it holds as revisions (paragraphs) as stored: the submission changed those it loaded.
        foreach ($entity->getFieldDefinitions() as $definition) {
            $target = $definition->getSetting('target_type');
            if ('entity_reference_revisions' === $definition->getType() && \is_string($target)) {
                $this->entities->getStorage($target)->resetCache();
            }
        }
        $fresh = $this->stored($entity);
        if (!$fresh instanceof ContentEntityInterface) {
            return ['entity' => null, 'form' => []];
        }
        $langcode = $entity->language()->getId();
        if (!$entity->isDefaultTranslation()) {
            if (!$fresh->hasTranslation($langcode)) {
                return null;
            }
            $fresh = $fresh->getTranslation($langcode);
        }
        $form = $this->entities->getFormObject($entity->getEntityTypeId(), $object->getOperation());
        $form->setEntity($fresh);
        $state = new FormState()->setFormObject($form)->set(self::RECORD, true);
        // The translation the page edits, and what Content Translation knows of it, which its elements' access reads.
        $state->set('langcode', $fresh->language()->getId());
        $state->set('content_translation', $submitted->get('content_translation'));
        // Its base form's alterations too (`hook_form_node_form_alter`).
        $id = $this->builder->getFormId($form, $state);
        $built = $this->builder->retrieveForm($id, $state);
        $this->builder->prepareForm($id, $built, $state);
        $built = $this->builder->doBuildForm($id, $built, $state);

        return ['entity' => $fresh, 'form' => $built];
    }

    /** The entity as its edit route loads it: its latest revision where the route asks for it (a moderated type's). */
    private function stored(ContentEntityInterface $entity): ?EntityInterface
    {
        $type = $entity->getEntityTypeId();
        $id = (string) $entity->id();
        $storage = $this->entities->getStorage($type);
        // @mago-expect analysis:mixed-assignment a request attribute, checked right below
        $route = $this->requests->getMainRequest()?->attributes->get(RouteObjectInterface::ROUTE_OBJECT);
        $parameter = $route instanceof Route ? $route->getOption('parameters')[$type] ?? null : null;
        if (!\is_array($parameter) || !($parameter['load_latest_revision'] ?? false)) {
            return $storage->loadUnchanged($id);
        }
        $storage->resetCache([$id]);

        return $this->repository->getActive($type, $id);
    }

    /**
     * The fields of the form as the page that saves opened it, which its grant signs: a record that is not stored
     * yet has no other, and a bare entity of its type would lack what the page prepared (a menu link's menu).
     *
     * @param Sharing $sharing
     *
     * @return array<string, SchemaField>
     */
    private function signed(array $sharing): array
    {
        $grant = $sharing['request']->request->get('_collaborate_grant');

        return $this->access->verify(
            \is_string($grant) ? $grant : '',
            $sharing['user'],
            \Drupal::time()->getCurrentTime(),
        )['fields'];
    }

    /**
     * The values the save recorded, by field: what the form submitted, as the schema types them, its items under
     * their keys. A multi-value field's items are those the entity holds once saved, in its order: Drupal leaves
     * an empty one out. A value the site derives on save (an alias, say) shows on the next page, and to the others
     * as the saved record's.
     *
     * @param array<string, SchemaField> $fields    the page's
     * @param array<string, SchemaField> $submitted the submitted form's, `initial` holding what it submitted
     * @param array<string, SchemaField> $signed    those the page's grant gave it
     *
     * @return array<string, mixed>
     */
    private function savedValues(array $fields, array $submitted, ContentEntityInterface $entity, array $signed): array
    {
        $values = [];
        $given = new FieldDefinitions($signed);
        $stored = self::byControl($fields);
        $shown = self::byControl($submitted);
        foreach ($fields + $submitted as $key => $field) {
            if (FieldDefinitions::prototype($key)) {
                continue;
            }
            // A text saved in another format than the record's, or than the page opened it in: what the draft holds of
            // the former stays unsaved, and the page followed nothing of the other, which the pages opened next start
            // from the record.
            $control = $field['formName'] ?? $key;
            if (
                ($stored[$control] ?? $key) !== $key
                || ($shown[$control] ?? $key) !== $key
                || $control !== $key && null === $given->definition($key)
            ) {
                continue;
            }
            $values[$key] = FieldNames::isMode($key)
                ? $field['initial']
                : self::typed(($submitted[$key] ?? $field)['initial'], $field['initial']);
        }
        foreach ($values as $key => $value) {
            $path = FieldNames::collectionPath($key);
            if ('collection' !== ($fields[$key] ?? $submitted[$key])['type'] || null === $path) {
                continue;
            }
            $name = ItemKeys::segments($path);
            if (1 !== \count($name) || !$entity->hasField($name[0])) {
                continue;
            }
            $saved = ItemKeys::savedKeys($entity->get($name[0]));
            if (null === $saved) {
                continue;
            }
            $values[$key] = $saved;
            foreach ($values as $member => $state) {
                $parsed = FieldNames::parseMember($member);
                if (
                    null === $parsed
                    || $parsed[0] !== $path
                    || 'member' !== ($fields[$member] ?? $submitted[$member])['type']
                ) {
                    continue;
                }

                $entry = $parsed[1];
                $order = array_search($entry, $saved, true);
                $values[$member] = [
                    'alive' => false !== $order,
                    'order' => false === $order ? 0 : $order + 1,
                    'recordId' => null,
                ];
            }
        }

        return $values;
    }

    /**
     * @param array<string, SchemaField> $fields
     *
     * @return array<string, string> the field of each control, by the control's name
     */
    private static function byControl(array $fields): array
    {
        $keys = [];
        foreach ($fields as $key => $field) {
            $keys[$field['formName'] ?? $key] = $key;
        }

        return $keys;
    }

    /** A submitted value, typed as the record's: a checkbox's `1` is true, a select's `''` among none is null. */
    private static function typed(mixed $value, mixed $as): mixed
    {
        return match (true) {
            \is_bool($as) => (bool) $value,
            \is_array($as) => \is_array($value) ? array_values($value) : [],
            // No choice and no number are null, as an empty text never is.
            null === $value => null,
            \is_string($as) => \is_scalar($value) ? (string) $value : '',
            \is_int($as) => is_numeric($value) ? (int) $value : $value,
            default => '' === $value ? null : $value,
        };
    }

    /** @return Sharing|null */
    private function sharing(FormStateInterface $state): ?array
    {
        $object = $state->getFormObject();
        $request = $this->requests->getMainRequest();
        $user = Collaborator::current($this->users, $this->collaborators, $this->role)?->user;
        if (
            !$this->access->enabled
            || !$object instanceof ContentEntityFormInterface
            || null === $request
            || null === $user
        ) {
            return null;
        }
        $entity = $object->getEntity();
        if (!$entity instanceof ContentEntityInterface) {
            return null;
        }
        $new = $entity->isNew();
        $class = self::draftClass($entity);
        $permission = $new ? DraftAccessCheckerInterface::CREATE : DraftAccessCheckerInterface::UPDATE;
        if (!$this->checker->canEdit($user, $permission, $class)) {
            return null;
        }
        $draft = $request->query->get('draft');

        return [
            'user' => $user,
            'entity' => $entity,
            'request' => $request,
            'permission' => $permission,
            'record' => [
                'entity' => $entity,
                'class' => $class,
                'new' => $new,
                'id' => $new ? null : (string) $entity->id(),
                'draft' => \is_string($draft) ? $draft : null,
            ],
        ];
    }

    /**
     * @param Sharing             $sharing
     * @param array<string, true> $except  the controls each page keeps to itself
     *
     * @return Scope
     */
    private function scope(array $form, array $sharing, array $except): array
    {
        $scope = $this->drafts->scope(
            $sharing['record'],
            $sharing['permission'],
            $sharing['request'],
            self::bounded(array_diff_key($this->fields($form), $except)),
        );

        return $scope['new'] ? ['fields' => $this->started($scope)] + $scope : $scope;
    }

    /**
     * A new entity's fields, each from what its draft started with: nothing else holds the entity, and a page opened
     * later, or by another editor, has defaults of its own (a date relative to now, the author), which differ from
     * the draft's without anyone having changed them.
     *
     * @param Scope $scope
     *
     * @return array<string, SchemaField>
     */
    private function started(array $scope): array
    {
        $fields = $scope['fields'];
        try {
            // Its fields alone: no event is past the last revision a 32-bit column holds.
            $draft = $this->journal->replay($scope['id'], $fields, 2_147_483_647)['fields'];
        } catch (DraftConflictException) {
            // No page joined it yet: it starts with this one's.
            return $fields;
        }
        foreach ($draft as $name => $state) {
            $own = $fields[$name] ?? null;
            if (
                null === $own
                || [$own['type'], $own['schema'] ?? null] !== [$state['type'], $state['schema'] ?? null]
            ) {
                continue;
            }
            $fields[$name]['initial'] = $state['saved'];
        }

        return $fields;
    }

    /** @return array<string, true> the controls a new entity's form started at the present second */
    private static function names(FormStateInterface $state): array
    {
        /** @var array<string, true> */
        return $state->get(self::PRESENT) ?? [];
    }

    /**
     * The controls of the dates that start at the present second ("Authored on"): every page of a new entity opens
     * with its own, which the others' would contradict.
     *
     * @return array<string, true>
     */
    private static function present(array $element): array
    {
        $names = [];
        foreach (self::elements($element) as $child) {
            foreach (self::startsNow($child) ? self::elements($child) : [] as $part) {
                $names[\is_string($part['#name'] ?? null) ? $part['#name'] : ''] = true;
            }
            $names += self::present($child);
        }

        return $names;
    }

    /** @return array<array-key, array<array-key, mixed>> */
    private static function elements(array $element): array
    {
        /** @var array<array-key, array<array-key, mixed>> */
        return array_filter(
            $element,
            static fn(mixed $child, string|int $key): bool => \is_array($child) && Element::child((string) $key),
            \ARRAY_FILTER_USE_BOTH,
        );
    }

    private static function startsNow(array $element): bool
    {
        if (!\in_array($element['#type'] ?? null, self::DATES, true)) {
            return false;
        }
        $date = ($element['#default_value'] ?? null) instanceof DrupalDateTime ? $element['#default_value'] : null;
        if (null === $date || $date->hasErrors()) {
            return false;
        }
        $clock = \Drupal::time();

        return $date->getTimestamp() >= $clock->getRequestTime() && $date->getTimestamp() <= $clock->getCurrentTime();
    }

    /**
     * The controls of the form a draft shares, by their `name`: the text ones as text, CKEditor 5's as rich text,
     * the others by value.
     *
     * A multi-value field's keyed items are a collection's entries ({@see ItemKeys}).
     *
     * @param bool $rich   whether a formatted text's value is its CKEditor 5's, shared as rich text
     * @param bool $fresh  whether a field's `initial` is what the form was submitted with, not what it showed
     *
     * @return array<string, SchemaField>
     */
    private function fields(array $element, bool $rich = false, bool $fresh = false): array
    {
        $fields = [];
        $options = 'checkboxes' === ($element['#type'] ?? null);
        foreach (Element::children($element) as $key) {
            $child = $element[$key];
            if (
                !\is_array($child)
                || !ItemAccess::given($child)
                || \is_string($key) && str_starts_with($key, '_collaborate_')
                // A paragraph's or an inline entity's field too, with all it holds. An option's key is a value.
                || !$options && $this->sensitive((string) $key)
            ) {
                continue;
            }
            if (true === ($child[ItemKeys::WIDGET] ?? false)) {
                $fields += $this->collection($child, $fresh);
                continue;
            }
            $type = \is_string($child['#type'] ?? null) ? $child['#type'] : null;
            $name = \is_string($child['#name'] ?? null) ? $child['#name'] : null;
            if ('text_format' === $type) {
                $format = self::format($child);
                // Without a format there is nothing to tell a peer's content by.
                if (null === $format) {
                    continue;
                }
                $editor = self::editor($format);
                $shared = 'ckeditor5' === $editor && \in_array('text_format', $this->rich, true);
                // A format edited in an editor the draft does not follow (another than CKEditor 5, or CKEditor 5 with
                // rich text not shared) hides the value's textarea: what is typed there would not be shared, and a
                // peer's edits would be lost, so the value stays out of the draft. Its summary does not.
                if (null !== $editor && !$shared) {
                    unset($child['value']);
                }
                // The format is each page's own, and names the fields of its content: pages in other formats share
                // none of it, so a text goes from one format to another through Drupal's filter alone. An item's
                // weight, which Drupal puts beside them, is its member's order.
                unset($child['format'], $child['_weight']);
                foreach ($this->fields($child, $shared, $fresh) as $field => $definition) {
                    $fields[$format . ':' . $field] = $definition + ['formName' => $field];
                }
                continue;
            }
            if (\in_array($type, self::DATES, true)) {
                $fields += $this->date($child, $type, $fresh);
                continue;
            }
            if (null !== $name && null !== $type && !$this->excluded($name)) {
                // A formatted text's own value is its editor's; a summary beside it is a plain textarea.
                $fields += $this->describe(
                    $child,
                    $type,
                    $name,
                    $rich && 'value' === $key && 'textarea' === $type,
                    $fresh,
                );
            }
            $fields += $this->fields($child, $rich, $fresh);
        }

        return $fields;
    }

    /**
     * A date's controls by value, each starting from what it shows of the stored date: they name no default of
     * their own, and a form shown again holds what was submitted. A time shown in the time zone of an editor who
     * chose another than the site's is theirs alone: its text is another moment for the others.
     *
     * @return array<string, SchemaField>
     */
    private function date(array $element, string $type, bool $fresh): array
    {
        $parts = self::elements($element);
        // The "datetime-local" control holds both.
        $timed =
            isset($parts['time'])
            || isset($parts['hour'])
            || 'datetime-local' === ($element['#date_date_element'] ?? null);
        if ($timed && !self::siteZone($element['#date_timezone'] ?? null)) {
            return [];
        }
        $shown = $fresh ? $element : self::shown($element, $type);
        $fields = $this->fields($element, fresh: true);
        foreach ($parts as $part => $control) {
            $name = \is_string($control['#name'] ?? null) ? $control['#name'] : '';
            if (!isset($fields[$name])) {
                continue;
            }
            $fields[$name]['initial'] = \is_scalar($shown[$part]['#value'] ?? null)
                ? (string) $shown[$part]['#value']
                : '';
            $fields[$name]['schema'] ??= self::DATE_SCHEMA;
        }

        return $fields;
    }

    /**
     * A date's element as Form API builds it from its default.
     *
     * @return array<array-key, mixed>
     */
    private static function shown(array $element, string $type): array
    {
        $state = new FormState();
        // Form API moves the date to the element's time zone, and rounds it: on a copy.
        $element['#default_value'] = ($element['#default_value'] ?? null) instanceof DrupalDateTime
            ? clone $element['#default_value']
            : null;
        $complete = [];
        if ('datelist' === $type) {
            $element['#value'] = Datelist::valueCallback($element, false, $state);

            return Datelist::processDatelist($element, $state, $complete);
        }
        $element['#value'] = Datetime::valueCallback($element, false, $state);

        return Datetime::processDatetime($element, $state, $complete);
    }

    /** Whether a date's time zone is every editor's: the site's, or one the element sets. */
    private static function siteZone(mixed $zone): bool
    {
        // @mago-expect analysis:mixed-assignment a configuration's value, checked right below
        $site = \Drupal::config('system.date')->get('timezone.default');

        return !\is_string($site) || '' === $site || $zone === $site || date_default_timezone_get() !== $zone;
    }

    /**
     * A keyed multi-value widget's items as a collection: a member per item in the order its weights give, the
     * items' fields under their keys, and the prototype of an item a peer adds, from the widget's empty row.
     *
     * @return array<string, SchemaField>
     */
    private function collection(array $widget, bool $fresh): array
    {
        $path = $widget['#attributes']['data-collaborate-collection'] ?? null;
        if (!\is_string($path)) {
            return [];
        }
        if (
            false === ($this->shared[$path] ?? true)
            || true !== ($widget[ItemKeys::WHOLE] ?? false)
            || ItemAccess::withholds($widget)
        ) {
            return $this->unshared($path);
        }
        $entries = [];
        $empty = null;
        foreach (Element::children($widget) as $delta) {
            if (!\is_int($delta) || !\is_array($widget[$delta][ItemKeys::KEY] ?? null)) {
                continue;
            }
            $key = $widget[$delta][ItemKeys::KEY]['#value'] ?? '';
            if (!\is_string($key) || '' === $key) {
                $empty ??= [$delta, 't' . $delta];
                continue;
            }
            $weight = $widget[$delta]['_weight']['#value'] ?? $delta;
            $entries[] = [$key, is_numeric($weight) ? (int) $weight : $delta, $delta];
        }
        usort($entries, static fn(array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]]);
        $fields = [];
        $keys = [];
        foreach ($entries as [$key, , $delta]) {
            $keys[] = $key;
            $fields[FieldNames::member($path, $key)] = [
                'type' => 'member',
                'initial' => ['alive' => true, 'order' => \count($keys), 'recordId' => null],
            ];
            $fields += self::unweighted($this->fields([$widget[$delta]], fresh: $fresh), $path, $key);
        }
        $fields[FieldNames::collection($path)] = ['type' => 'collection', 'initial' => $keys];
        $fields[FieldNames::prototype($path)] = [
            'type' => 'member',
            'initial' => ['alive' => false, 'order' => 0, 'recordId' => null],
        ];
        $paragraphs = $widget[ItemKeys::PARAGRAPHS] ?? null;
        if (\is_array($paragraphs)) {
            // A paragraph of any type a peer adds: each type's subform.
            /** @var array{types: list<string>, mode: string} $paragraphs */
            $prototype = $this->paragraphPrototypes($paragraphs, $path);

            return [] === $prototype ? $this->unshared($path) : $fields + $prototype;
        }
        [$source, $from] = $empty ?? ([] === $entries ? [null, null] : [$entries[0][2], $entries[0][0]]);
        if (null === $source) {
            return $this->unshared($path);
        }
        $prefix = $path . '[' . $from . ']';
        $prototype = [];
        foreach (self::unweighted($this->fields([$widget[$source]]), $path, (string) $from) as $name => $field) {
            // A formatted text's field is its format's, then the control's name.
            $control = $field['formName'] ?? $name;
            if (!str_starts_with($control, $prefix)) {
                continue;
            }
            $lead = substr($name, 0, \strlen($name) - \strlen($control));
            if (null === $empty) {
                $field['initial'] = match (true) {
                    FieldNames::isMode($name) => $field['initial'],
                    \is_string($field['initial']) => '',
                    \is_bool($field['initial']) => false,
                    \is_array($field['initial']) => [],
                    default => null,
                };
            }
            if (isset($field['formName'])) {
                $field['formName'] = FieldNames::entryPrototype($path) . substr($field['formName'], \strlen($prefix));
            }
            $prototype[$lead . FieldNames::entryPrototype($path) . substr($control, \strlen($prefix))] = $field;
        }

        return [] === $prototype ? $this->unshared($path) : $fields + $prototype;
    }

    /**
     * Leaves a list out of the draft, for good: an item the page then removes shows no more what it withheld.
     *
     * @return array<string, never>
     */
    private function unshared(string $path): array
    {
        $this->shared[$path] = false;

        return [];
    }

    /**
     * The fields of a new paragraph of each type, under the placeholder of its key: its subform, as Paragraphs
     * builds it, on a form of its own. None when a type's form withholds a control of it.
     *
     * @param array{types: list<string>, mode: string} $paragraphs
     *
     * @return array<string, SchemaField>
     */
    private function paragraphPrototypes(array $paragraphs, string $path): array
    {
        $prototypes = [];
        $storage = $this->entities->getStorage('paragraph');
        foreach ($paragraphs['types'] as $type) {
            $paragraph = $storage->create(['type' => $type]);
            \assert($paragraph instanceof ContentEntityInterface);
            $state = new FormState();
            if (null !== $this->form) {
                $state->setFormObject($this->form);
            }
            $subform = [
                '#parents' => [...ItemKeys::segments($path), FieldNames::PLACEHOLDER, 'subform'],
                '#array_parents' => [],
                '#tree' => true,
            ];
            EntityFormDisplay::collectRenderDisplay($paragraph, $paragraphs['mode'])->buildForm(
                $paragraph,
                $subform,
                $state,
            );
            $built = $this->builder->doBuildForm('collaborate_paragraph_' . $type, $subform, $state);
            ItemKeys::rename($built);
            if (ItemAccess::withholds($built)) {
                return [];
            }
            $prototypes += $this->fields($built);
        }

        return $prototypes;
    }

    /**
     * An item's fields but its weight: the members' order is the items', which each page numbers their weights by.
     *
     * @param array<string, SchemaField> $fields
     *
     * @return array<string, SchemaField>
     */
    private static function unweighted(array $fields, string $path, string $key): array
    {
        unset($fields[$path . '[' . $key . '][_weight]']);

        return $fields;
    }

    /** @return array<string, SchemaField> */
    private function describe(array $control, string $type, string $name, bool $rich, bool $fresh = false): array
    {
        $value = $fresh ? $control['#value'] ?? null : $control['#default_value'] ?? null;
        if ('checkbox' === $type) {
            $value = (bool) $value;
        }
        if (\in_array($type, self::TEXT, true)) {
            $kind = $rich ? 'rich' : 'text';
            $fields = [$name => [
                'type' => $kind,
                'initial' => \is_scalar($value) ? (string) $value : '',
                'formName' => $name,
                'schema' => 'ckeditor5-' . $this->editorVersion . ':collaborate-2:' . $kind . ':full',
            ]];
            if ($rich) {
                $fields[FieldNames::mode($name)] = [
                    'type' => 'value',
                    'initial' => 'wysiwyg',
                    'formName' => FieldNames::mode($name),
                ];
            }

            return $fields;
        }
        if ('radio' === $type || !\in_array($type, self::VALUE, true)) {
            // A radio is its group's: the radios element names the value.
            return (
                'radios' === $type
                    ? [$name => [
                        'type' => 'value',
                        'initial' => \is_scalar($value) && !\in_array((string) $value, ['', self::NONE], true)
                            ? (string) $value
                            : null,
                        'formName' => $name,
                        'schema' => self::CHOICE_SCHEMA,
                        'options' => self::options($control),
                    ]]
                    : []
            );
        }
        if ('select' === $type) {
            return self::select($control, $name, $value);
        }

        if ('number' === $type) {
            return [$name => [
                'type' => 'value',
                'initial' => self::number($value),
                'formName' => $name,
                'schema' => self::NUMBER_SCHEMA,
            ]];
        }

        $field = [
            'type' => 'value',
            'initial' => match (true) {
                'entity_autocomplete' === $type => self::autocompleteText($value),
                // A weight is a number: the form submits its text.
                'weight' === $type => is_numeric($value) ? (int) $value : 0,
                default => self::value($value),
            },
            'formName' => $name,
        ];

        return [$name => 'language_select' === $type ? $field + ['options' => self::options($control)] : $field];
    }

    /**
     * A number's text, none for an emptied one: a decimal without the zeros a database ends it with (1.50), or does
     * not.
     */
    private static function number(mixed $value): ?string
    {
        if (!is_numeric($value)) {
            return null;
        }
        $text = trim((string) $value);

        return 1 === preg_match('/^-?\d+\.\d+$/D', $text) ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * A select's choice as its control tells it, whatever the form's default is made of: option keys, as text; the
     * first option when a single one has none, as browsers show it.
     *
     * @return array<string, SchemaField>
     */
    private static function select(array $control, string $name, mixed $value): array
    {
        $chosen = array_map(
            strval(...),
            array_values(array_filter(\is_array($value) ? $value : [$value], \is_scalar(...))),
        );
        $multiple = true === ($control['#multiple'] ?? false);
        $options = self::options($control);
        $key = $multiple ? $name . '[]' : $name;

        return [$key => [
            'type' => 'value',
            'initial' => $multiple ? array_values(array_diff($chosen, [self::NONE])) : $chosen[0] ?? $options[0] ?? '',
            'formName' => $key,
            'schema' => self::CHOICE_SCHEMA,
            'options' => $options,
        ]];
    }

    /**
     * What a control offers its user, which the draft takes nothing else for: a workflow's transitions, say, are
     * those of who chooses.
     *
     * @return list<string>
     */
    private static function options(array $control): array
    {
        $options = \is_array($control['#options'] ?? null) ? $control['#options'] : [];

        return array_map(strval(...), array_keys(OptGroup::flattenOptions($options)));
    }

    /**
     * Leaves out of a draft the selects whose options its grant, which each request carries, has no room for.
     *
     * @param array<string, SchemaField> $fields
     *
     * @return array<string, SchemaField>
     */
    private static function bounded(array $fields): array
    {
        $size = 0;
        foreach ($fields as $name => $field) {
            $length = \strlen(json_encode($field['options'] ?? [], \JSON_THROW_ON_ERROR));
            if (($size + $length) > self::MAX_OPTIONS) {
                unset($fields[$name]);
                continue;
            }
            $size += $length;
        }

        return $fields;
    }

    /** What an entity autocomplete shows: its entities as "label (id), label (id)", none as empty text. */
    private static function autocompleteText(mixed $value): string
    {
        if (\is_array($value) || $value instanceof EntityInterface) {
            return EntityAutocomplete::getEntityLabels(array_filter(
                \is_array($value) ? $value : [$value],
                static fn(mixed $entity): bool => $entity instanceof EntityInterface,
            ));
        }

        return \is_scalar($value) ? (string) $value : '';
    }

    private static function value(mixed $value): mixed
    {
        if (\is_scalar($value) || null === $value) {
            return $value;
        }
        if (\is_array($value)) {
            return array_values(array_filter($value, static fn(mixed $item): bool => \is_scalar($item)));
        }
        return null;
    }

    private function excluded(string $name): bool
    {
        $base = (string) strtok($name, '[');

        return \in_array($base, self::INTERNAL, true) || $this->sensitive($base);
    }

    /** Whether the configuration holds a field's name sensitive: its value never enters a draft. */
    private function sensitive(string $name): bool
    {
        return \in_array(strtolower(str_replace(['_', '-'], '', $name)), $this->sensitive, true);
    }

    /**
     * The format a formatted text shows (chosen anew in a rebuilt form) when it is one the field offers, else its own.
     */
    private static function format(array $element): ?string
    {
        // @mago-expect analysis:mixed-assignment a render array's element, checked right below
        $select = $element['format']['format'] ?? [];
        // @mago-expect analysis:mixed-assignment a submitted value, checked right below
        $shown = \is_array($select) ? $select['#value'] ?? null : null;
        // @mago-expect analysis:mixed-assignment a render array's value, checked right below
        $format = \is_string($shown) && \is_array($select['#options'] ?? null) && isset($select['#options'][$shown])
            ? $shown
            : $element['format']['format']['#default_value'] ?? $element['#format'] ?? null;

        return \is_string($format) && '' !== $format ? $format : null;
    }

    /** The editor a format is edited with (`ckeditor5`), or null for a plain textarea. */
    private static function editor(string $format): ?string
    {
        $entities = \Drupal::entityTypeManager();
        // A site without the Editor module edits every format in a plain textarea.
        if (!$entities->hasDefinition('editor')) {
            return null;
        }
        // @mago-expect analysis:mixed-assignment a config entity's value: checked right below
        $editor = $entities->getStorage('editor')->load($format)?->get('editor');

        return \is_string($editor) ? $editor : null;
    }

    /**
     * Marks every item of the form, the element a peer's field mark outlines; of its collections, those the draft
     * carries alone: the page would take the items of another for ones a peer removed.
     *
     * @param array<string, SchemaField> $fields
     */
    private static function mark(array &$element, array $fields): void
    {
        $attributes = \is_array($element['#attributes'] ?? null) ? $element['#attributes'] : [];
        $path = $attributes['data-collaborate-collection'] ?? null;
        if (\is_string($path) && !isset($fields[FieldNames::collection($path)])) {
            $element['#attributes'] = array_diff_key($attributes, ['data-collaborate-collection' => true]);
        }
        foreach (Element::children($element) as $key) {
            if (!\is_array($element[$key])) {
                continue;
            }
            if (
                isset($element[$key]['#name'])
                || isset($element[$key]['#type']) && 'container' !== $element[$key]['#type']
            ) {
                $element[$key]['#wrapper_attributes']['data-collaborate-row'] = '';
            }
            self::mark($element[$key], $fields);
        }
    }

    /** The URL of an entity's edit page, `__record__` standing for its id. */
    private function editUrl(ContentEntityInterface $entity): string
    {
        $type = $entity->getEntityTypeId();
        if (!$entity->getEntityType()->hasLinkTemplate('edit-form')) {
            return '';
        }
        $url = Url::fromRoute(
            'entity.' . $type . '.edit_form',
            [$type => self::PLACEHOLDER],
            $entity->isNew() || $entity->isDefaultTranslation() ? [] : ['language' => $entity->language()],
        )->toString();

        return str_replace((string) self::PLACEHOLDER, '__record__', \is_string($url) ? $url : $url->getGeneratedUrl());
    }
}
