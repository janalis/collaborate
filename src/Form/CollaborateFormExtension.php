<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Form;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Janalis\Collaborate\Access\DraftAccessCheckerInterface;
use Janalis\Collaborate\Access\RecordDraftAccessCheckerInterface;
use Janalis\Collaborate\Doctrine\RecordIdentifier;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\FieldKeyResolver;
use Janalis\Collaborate\Draft\FieldKeyResolverInterface;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Draft\RecordIdentifierInterface;
use Janalis\Collaborate\Identity\CollaboratorProviderInterface;
use Janalis\Collaborate\Security\Collaborator;
use Janalis\Collaborate\Security\CurrentUserInterface;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyPathInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Shares the root form of an edit or new page as a draft: it describes the form's editable fields (the
 * field schema the grant signs), keys collection entries stably, holds the draft's save lock across a
 * signed submission and renders the `data-collaborate` attribute. {@see FormContextInterface} says which
 * record the page edits; without one, or with drafts disabled, the extension does nothing.
 *
 * @phpstan-import-type Scope from DraftAccess
 * @phpstan-import-type FormRecord from FormContextInterface
 *
 * @phpstan-type Sharing array{user: UserInterface, record: FormRecord, context: FormContextInterface, request: Request, permission: 'create'|'update'}
 *
 * @phpstan-type Options array{max_update_bytes?: int, rich_text?: array{block_prefixes?: list<string>, schema_option?: string|null, ckeditor_version?: string|null, ...}, position_field?: string, sensitive_fields?: list<string>, replay?: array{connected?: int, disconnected?: int, join_retry?: int, next_editor_grace?: int, ...}, label_length?: int, ...}
 */
final class CollaborateFormExtension extends AbstractTypeExtension
{
    /** The bar's, dialogs' and notices' strings, by the key the client reads them under (domain `collaborate`). */
    public const array MESSAGES = FormDraft::MESSAGES;

    /** @var \WeakMap<FormInterface, string> Collections whose data is a plain list, which stores no key, with their paths. */
    private \WeakMap $lists;

    /** @var \WeakMap<FormInterface, array{Collection<array-key, mixed>, array<string, non-empty-list<array-key>>}> The record's own collections a form edits by reference, with the keys each stable key stands for. */
    private \WeakMap $collections;

    /** @var \WeakMap<\ArrayObject<string, string>, array<string, string>> The `error_mapping` the host gave each collection, by the one its form reads. */
    private \WeakMap $errorMappings;

    /** Describes the fields of the root form. */
    private readonly FormSchemaDescriber $schema;

    /** The default `collaborate.drafts.position_field`: the child that marks an ordered collection entry. */
    public const string POSITION_FIELD = 'position';

    /**
     * @param FormDraft $drafts the draft of the root form, whatever builds it: its scope, its configuration, its locked save
     * @param Options $options the `collaborate.drafts` configuration
     */
    public function __construct(
        private readonly DraftAccess $access,
        private readonly DraftJournal $journal,
        private readonly FormDraft $drafts,
        private readonly ?FormContextInterface $context,
        private readonly RequestStack $requests,
        private readonly CurrentUserInterface $security,
        private readonly CollaboratorProviderInterface $collaborators,
        private readonly DraftAccessCheckerInterface $checker,
        RecordIdentifierInterface $identifier = new RecordIdentifier(),
        FieldKeyResolverInterface $keys = new FieldKeyResolver(),
        ?ImportMapConfigReader $importMap = null,
        private readonly string $role = 'ROLE_ADMIN',
        array $options = [],
    ) {
        $this->lists = new \WeakMap();
        $this->collections = new \WeakMap();
        $this->errorMappings = new \WeakMap();
        $this->schema = new FormSchemaDescriber($identifier, $keys, $importMap, $options);
    }

    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault(OfferedChoices::OPEN, false);
        $resolver->setAllowedTypes(OfferedChoices::OPEN, 'bool');
        if (!$this->access->enabled || null === $this->context) {
            return;
        }
        // The validator's extension gives the option its default, whichever of the two comes first.
        $resolver->setDefined('error_mapping');
        // A collection's is completed once it is submitted, by mapErrors(); the options of a built form are fixed.
        $resolver->addNormalizer(
            'error_mapping',
            /** @param array<string, string> $mapping */
            static fn(Options $options, array $mapping): array|\ArrayObject => isset($options['entry_type'])
                ? new \ArrayObject($mapping)
                : $mapping,
        );
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $context = $this->context;
        if (!$this->access->enabled || null === $context) {
            return;
        }
        $builder->addEventListener(
            FormEvents::PRE_SET_DATA,
            function (FormEvent $event) use ($context): void {
                $form = $event->getForm();
                // What the form held before it is given other data.
                unset($this->lists[$form], $this->collections[$form]);
                if (!$this->isCollection($form) || null === $this->user()) {
                    return;
                }
                $record = $context->current();
                if (null === $record || $form->getRoot()->getConfig()->getData() !== $record['entity']) {
                    return;
                }
                $data = self::entries($event->getData());
                if (null === $data) {
                    return;
                }
                $aliases = $this->aliases($record);
                $path = $this->path($form);
                // A plain list keeps no key of its own: a save checkpointed its entries' keys in the order it
                // stored them, so the reopened entries take those keys instead of their positions.
                $listKeys = \is_array($data) && array_is_list($data) ? $this->listKeys($record)[$path] ?? [] : [];
                if (\count($listKeys) !== \count($data)) {
                    $listKeys = [];
                }
                $keyed = [];
                $names = [];
                foreach ($data as $key => $_) {
                    $recordId = $this->schema->recordId($data[$key]);
                    $stable = null !== $recordId
                        ? $aliases[$path][$recordId] ?? $this->memberKey($recordId)
                        : $listKeys[$key] ?? (string) $key;
                    if (ctype_digit($stable)) {
                        $stable = 'p' . $stable;
                    }
                    $keyed[$stable] = $data[$key];
                    $names[$stable][] = $key;
                }
                if (\is_array($data) && array_is_list($data)) {
                    $this->lists[$form] = $path;
                }
                if ($data instanceof Collection && $form->getConfig()->getByReference()) {
                    $this->collections[$form] = [$data, $names];
                }
                $event->setData($data instanceof Collection ? new ArrayCollection($keyed) : $keyed);
            },
            512,
        );
        $builder->addEventListener(
            FormEvents::PRE_SUBMIT,
            function (FormEvent $event): void {
                $form = $event->getForm();
                $data = self::arrayOrNull($event->getData());
                if (!$this->isCollection($form) || null === $data) {
                    return;
                }
                // ResizeFormListener has resolved the stable keys. Keep its child
                // iteration order aligned with the submitted collection order.
                foreach (array_keys($data) as $name) {
                    if (!$form->has((string) $name)) {
                        continue;
                    }

                    $child = $form->get((string) $name);
                    $form->remove((string) $name);
                    $form->add($child);
                }
            },
            -1024,
        );
        $builder->addEventListener(
            FormEvents::SUBMIT,
            function (FormEvent $event): void {
                $form = $event->getForm();
                $submitted = self::entries($event->getData());
                $edited = $this->collections[$form] ?? null;
                if (null !== $edited && $submitted instanceof Collection) {
                    [$collection, $names] = $edited;
                    self::synchronize($collection, $names, $submitted);
                    $event->setData($collection);
                } elseif (isset($this->lists[$form]) && \is_array($submitted)) {
                    // The stable keys name the form's children only: a plain array goes back to the record as a list,
                    // in the submitted order the children follow.
                    $event->setData(array_values(array_replace(
                        array_intersect_key($form->all(), $submitted),
                        $submitted,
                    )));
                }
            },
            -1024,
        );
        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            function (FormEvent $event) use ($context): void {
                $form = $event->getForm();
                $record = $context->current();
                if (null !== $record && $form->getConfig()->getData() === $record['entity']) {
                    $this->mapErrors($form);
                }
            },
            // Before the form is validated.
            1,
        );
        $builder->addEventListener(
            FormEvents::PRE_SUBMIT,
            function (FormEvent $event): void {
                $form = $event->getForm();
                $sharing = $this->sharing($form);
                if (null === $sharing) {
                    return;
                }
                ['user' => $user, 'request' => $request] = $sharing;
                $scope = $this->scope($form, $sharing);
                // Validation re-renders must describe the saved record, not the
                // submitted values that Symfony is about to map onto its entity.
                $request->attributes->set('_collaborate_form_scope', ['form' => $form, 'scope' => $scope]);
                // Non-JavaScript clients keep the ordinary Symfony submission path.
                // Their writes are detected as external changes by active drafts.
                $this->drafts->begin($request, $user, $scope, fn(): array => array_map(
                    static fn(array $field): mixed => $field['initial'],
                    $this->schema->fields($form, $scope['new'], fresh: true),
                ));
            },
            2048,
        );
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if ($this->isCollection($form) && $this->inSchema($form)) {
            /** @var array<string, mixed> $rowAttributes */
            $rowAttributes = $view->vars['row_attr'];
            $rowAttributes['data-collaborate-collection'] = $this->path($form);
            $view->vars['row_attr'] = $rowAttributes;
            // Every stock form theme renders the widget's `attr` and each entry's `row_attr`: the scripts find the
            // entries, and the element a peer's entry is added to, by these attributes whatever the theme.
            /** @var array<string, mixed> $attributes */
            $attributes = $view->vars['attr'];
            $attributes['data-collaborate-entries'] = $this->path($form);
            /** @var string $placeholder CollectionType's option, `__name__` unless set. */
            $placeholder = $form->getConfig()->getOption('prototype_name', '__name__');
            $attributes['data-collaborate-placeholder'] = $placeholder;
            $view->vars['attr'] = $attributes;
            foreach (self::childrenOf($view) as $entry) {
                self::addRowAttribute($entry, 'data-collaborate-entry');
            }
        }
        $sharing = $this->sharing($form);
        if (null === $sharing) {
            return;
        }
        ['user' => $user, 'request' => $request, 'context' => $context] = $sharing;
        $scope = $this->scope($form, $sharing);
        // Of this page, the one shown again after an error too, whose scope is the submission's.
        $scope['fields'] = OfferedChoices::sign($scope['fields'], $form, $view, $this->drafts->room($scope['fields']));
        $configuration = $this->drafts->configuration($scope, $user, $request, $context->editUrl());
        if (null === $configuration) {
            return;
        }
        /** @var array<string, mixed> $attributes */
        $attributes = $view->vars['attr'];
        $attributes['data-collaborate'] = json_encode($configuration, \JSON_THROW_ON_ERROR);
        $view->vars['attr'] = $attributes;
        self::markRows($view);
        // Only a new record's scope has a draft of its own.
        if (null !== $scope['draft']) {
            /** @var string $action */
            $action = $view->vars['action'];
            $view->vars['action'] =
                FormDraft::action('' !== $action ? $action : $request->getRequestUri(), $scope['draft'])
                ?? $view->vars['action'];
        }
    }

    /**
     * Marks the row of every field below `$view`, collection prototypes included, with `data-collaborate-row`: a
     * peer's field mark outlines that row, and a focused widget names the field of its row, whatever the theme.
     */
    private static function markRows(FormView $view): void
    {
        foreach (self::childrenOf($view) as $child) {
            self::addRowAttribute($child, 'data-collaborate-row');
            self::markRows($child);
        }
    }

    /**
     * The children of `$view`, its collection prototype included.
     *
     * @return array<array-key, FormView>
     */
    private static function childrenOf(FormView $view): array
    {
        $children = $view->children;
        if (($view->vars['prototype'] ?? null) instanceof FormView) {
            $children[] = $view->vars['prototype'];
        }

        return $children;
    }

    /** Adds an empty attribute to the row of `$view`, keeping the attributes already there. */
    private static function addRowAttribute(FormView $view, string $name): void
    {
        /** @var array<string, mixed> $rowAttributes */
        $rowAttributes = $view->vars['row_attr'] ?? [];
        $rowAttributes[$name] ??= '';
        $view->vars['row_attr'] = $rowAttributes;
    }

    /** The signed-in user when they hold the collaboration role and can collaborate. */
    private function user(): ?UserInterface
    {
        return Collaborator::current($this->security, $this->collaborators, $this->role)?->user;
    }

    /**
     * Whether a form of the page is part of the shared schema: its root form shares a draft, and neither it nor
     * an ancestor is left out of the schema {@see FormSchemaDescriber::fields()} describes.
     */
    private function inSchema(FormInterface $form): bool
    {
        for ($parent = $form->getParent(); null !== $parent; $parent = $form->getParent()) {
            if ($this->schema->excluded($form)) {
                return false;
            }
            $form = $parent;
        }

        return null !== $this->sharing($form);
    }

    /**
     * Who shares the draft of the root form `$form`, its record, the page's context, the main request and the
     * permission the draft needs; null when the form shares none.
     *
     * @return Sharing|null
     */
    private function sharing(FormInterface $form): ?array
    {
        if (!$this->access->enabled || null !== $form->getParent()) {
            return null;
        }
        $context = $this->context;
        $user = $this->user();
        $record = $context?->current();
        $request = $this->requests->getMainRequest();
        if (null === $user || null === $record || null === $request || $form->getData() !== $record['entity']) {
            return null;
        }
        $permission = $record['new'] ? DraftAccessCheckerInterface::CREATE : DraftAccessCheckerInterface::UPDATE;
        if (
            !$this->checker->canEdit($user, $permission, $record['class'])
            || $this->checker instanceof RecordDraftAccessCheckerInterface
            && !$this->checker->canEditRecord(
                $user,
                $permission,
                $record['class'],
                $record['new'] ? null : $record['id'],
            )
        ) {
            return null;
        }

        return [
            'user' => $user,
            'record' => $record,
            'context' => $context,
            'request' => $request,
            'permission' => $permission,
        ];
    }

    /**
     * @param Sharing $sharing
     *
     * @return Scope
     */
    private function scope(FormInterface $form, array $sharing): array
    {
        ['record' => $record, 'request' => $request, 'permission' => $permission] = $sharing;
        /** @var array{form: FormInterface, scope: Scope}|null $submitted */
        $submitted = $request->attributes->get('_collaborate_form_scope');
        if (null !== $submitted && $submitted['form'] === $form) {
            return $submitted['scope'];
        }

        return $this->drafts->scope($record, $permission, $request, $this->schema->fields($form, $record['new']));
    }

    private function isCollection(FormInterface $form): bool
    {
        return \in_array('collection', $this->schema->types($form), true);
    }

    private function path(FormInterface $form): string
    {
        $parts = [$form->getName()];
        for ($parent = $form->getParent(); null !== $parent; $parent = $parent->getParent()) {
            array_unshift($parts, $parent->getName());
        }

        return (
            array_shift($parts) . implode('', array_map(static fn(string $part): string => '[' . $part . ']', $parts))
        );
    }

    /** @return array<array-key, mixed>|Collection<array-key, mixed>|null A collection form's data, when it holds entries. */
    private static function entries(mixed $data): array|Collection|null
    {
        return \is_array($data) || $data instanceof Collection ? $data : null;
    }

    /**
     * Writes submitted entries back to the collection the form edits by reference, as Symfony does without the
     * stable keys: the record keeps its own collection, where Doctrine would delete the rows of a replaced one, and
     * an entry nobody changed is not touched.
     *
     * @param Collection<array-key, mixed> $collection
     * @param array<string, non-empty-list<array-key>> $names the keys of each entry the form was built with, by
     *   stable key: several for an entry the collection holds more than once, which the form shows once
     * @param Collection<array-key, mixed> $submitted  the entries, by stable key
     */
    private static function synchronize(Collection $collection, array $names, Collection $submitted): void
    {
        foreach ($names as $stable => $keys) {
            $kept = $submitted->containsKey($stable);
            /** @var mixed $entry */
            $entry = $submitted->get($stable);
            // The form shows the last of several.
            if ($kept && $entry === $collection->get($keys[\count($keys) - 1])) {
                continue;
            }
            foreach ($keys as $key) {
                if ($kept) {
                    $collection->set($key, $entry);
                } else {
                    $collection->remove($key);
                }
            }
        }
        // Keys that say something, a locale say, are kept; those of a list are the page's own, and say nothing.
        $keyed = array_any($names, static fn(array $keys): bool => \is_string($keys[0]));
        foreach (array_diff($submitted->getKeys(), array_keys($names)) as $added) {
            if ($keyed && !$collection->containsKey($added)) {
                $collection->set($added, $submitted->get($added));
            } else {
                $collection->add($submitted->get($added));
            }
        }
    }

    /**
     * Names, in the `error_mapping` of each collection below `$form`, the entry each key of the record's stands for:
     * a violation is found under that key, and the entry's form has a stable key.
     */
    private function mapErrors(FormInterface $form): void
    {
        foreach ($form as $child) {
            $this->mapErrors($child);
        }
        /** @var \ArrayObject<string, string>|array<string, string>|null $mapping */
        $mapping = $form->getConfig()->getOption('error_mapping');
        if (!$mapping instanceof \ArrayObject) {
            return;
        }
        $stored = self::stored($form);
        $rules = [];
        foreach ($form as $name => $entry) {
            $key = array_search($entry->getData(), $stored, true);
            if (false !== $key) {
                $rules['[' . $key . ']'] = $name;
                // Another entry of the same value is the next.
                unset($stored[$key]);
            }
        }
        // Forms of one builder share their options: the rules of another are not kept.
        $this->errorMappings[$mapping] ??= $mapping->getArrayCopy();
        $mapping->exchangeArray($rules + $this->errorMappings[$mapping]);
    }

    /**
     * The entries of a submitted collection as the record holds them, which an adder or a setter may key as it likes;
     * as its form holds them when its property cannot be read.
     *
     * @return array<array-key, mixed>
     */
    private static function stored(FormInterface $form): array
    {
        /** @var mixed $record */
        $record = $form->getParent()?->getData();
        /** @var PropertyPathInterface $path null for a root form without a name alone, which no record holds */
        $path = $form->getPropertyPath();
        $accessor = PropertyAccess::createPropertyAccessor();
        $entries = null;
        if ((\is_object($record) || \is_array($record)) && $accessor->isReadable($record, $path)) {
            $entries = self::entries($accessor->getValue($record, $path));
        }
        $entries ??= self::entries($form->getData()) ?? [];

        return $entries instanceof Collection ? $entries->toArray() : $entries;
    }

    /** @return array<array-key, mixed>|null */
    private static function arrayOrNull(mixed $value): ?array
    {
        return \is_array($value) ? $value : null;
    }

    private function memberKey(string $id): string
    {
        return preg_match('/^[a-zA-Z0-9_-]{1,79}$/D', $id) ? 'i' . $id : 'h' . hash('sha256', $id);
    }

    /**
     * @param FormRecord $record
     *
     * @return array<string, array<string, string>>
     */
    private function aliases(array $record): array
    {
        /** @var array<string, array<string, string>> */
        return $this->draftLookup($record, '_collaborate_aliases', $this->journal->aliases(...));
    }

    /**
     * @param FormRecord $record
     *
     * @return array<string, list<string>>
     */
    private function listKeys(array $record): array
    {
        /** @var array<string, list<string>> */
        return $this->draftLookup($record, '_collaborate_list_keys', $this->journal->listKeys(...));
    }

    /** What the edited record's draft says about its collections, read once per request; a New page has no record.
     *
     * @param FormRecord                                                $record
     * @param \Closure(string): array<string, array<array-key, string>> $read
     *
     * @return array<string, array<array-key, string>>
     */
    private function draftLookup(array $record, string $key, \Closure $read): array
    {
        $request = $this->requests->getMainRequest();
        if ($record['new'] || null === $request) {
            return [];
        }
        if (!$request->attributes->has($key)) {
            $request->attributes->set($key, $read($this->access->draftId($record['class'], (string) $record['id'])));
        }

        /** @var array<string, array<array-key, string>> */
        return $request->attributes->get($key);
    }
}
